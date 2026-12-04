<?php

namespace App\Services\Partners;

use App\Models\PartnerAccount;
use App\Models\PartnerFamily;
use App\Models\PartnerSettlement;
use App\Models\PartnerSettlementAck;
use App\Models\PartnerSettlementPayout;
use App\Models\PartnerSettlementRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «طلب سحب المستحقات» — built on the existing settlement workflow, no second wallet:
 *   family signs a request (cash or bank transfer)  → a statement is created for exactly its settleable due (the due is reserved)
 *   pending_review   → partner approves (owner PIN above the limit)   → awaiting_payment
 *                    → partner rejects with a reason                    → rejected (the statement is cancelled, the due is free)
 *   awaiting_payment → partner pays: bank reference + proof, or cash handover → paid_awaiting_ack
 *   paid_awaiting_ack→ family signs the receipt                         → completed (locked)
 * Only the partner the family belongs to sees or acts on its requests.
 */
class PartnerWithdrawalService
{
    public function __construct(
        private readonly PartnerFinanceService $finance,
        private readonly PartnerSettlementService $settlements,
        private readonly PartnerFamilyNotifier $notify,
        private readonly PartnerFinanceAuditor $audit,
    ) {}

    public static function minimum(PartnerAccount|int $partner): float
    {
        $p = $partner instanceof PartnerAccount ? $partner : PartnerAccount::query()->find($partner);

        return (float) ($p?->min_withdrawal ?? 80);
    }

    /** What the family can withdraw now, what is still pending (not yet settleable or in process), what was paid. */
    public function balances(PartnerFamily $family): array
    {
        $partner = PartnerAccount::query()->findOrFail($family->partner_account_id);
        $available = round((float) $this->finance->ledger($partner, null, null, [$family->id], true, true)->sum('due'), 2);
        $unpaid = round((float) $this->finance->ledger($partner, null, null, [$family->id], true)->sum('due'), 2);
        $open = PartnerSettlementRequest::query()->where('partner_family_id', $family->id)->whereNotNull('number')
            ->whereIn('status', PartnerSettlementRequest::OPEN)->sum('amount');
        $paid = (float) PartnerSettlementPayout::query()->where('partner_family_id', $family->id)->sum('amount');

        return [
            'available' => max(0, $available),
            'pending' => round(max(0, $unpaid - $available) + (float) $open, 2),
            'reserved' => round((float) $open, 2),
            'paid' => round($paid, 2),
            'minimum' => self::minimum($partner),
        ];
    }

    public function familyOverview(PartnerFamily $family): array
    {
        return $this->balances($family) + [
            'requests' => PartnerSettlementRequest::query()->where('partner_family_id', $family->id)->whereNotNull('number')
                ->latest('id')->limit(100)->get()->map(fn ($r) => $this->payload($r, false))->values()->all(),
            'next_request_at' => $this->finance->familyDues($family)['next_request_at'],
        ];
    }

    public function request(PartnerFamily $family, array $d, ?string $ip): PartnerSettlementRequest
    {
        PartnerSettlementService::signature((string) ($d['signature'] ?? ''));
        $method = $d['method'] ?? null;
        if (! in_array($method, ['cash', 'bank_transfer'], true)) {
            throw ValidationException::withMessages(['method' => ['اختاري طريقة الاستلام: نقداً أو تحويل بنكي.']]);
        }
        $bank = [];
        if ($method === 'bank_transfer') {
            $iban = self::normalizeIban((string) ($d['iban'] ?? ''));
            $errors = [];
            if (mb_strlen(trim((string) ($d['account_holder'] ?? ''))) < 3) {
                $errors['account_holder'] = ['اكتبي اسم صاحب الحساب.'];
            }
            if (mb_strlen(trim((string) ($d['bank_name'] ?? ''))) < 2) {
                $errors['bank_name'] = ['اكتبي اسم البنك.'];
            }
            if (! self::validIban($iban)) {
                $errors['iban'] = ['رقم الآيبان غير صحيح. الآيبان السعودي يبدأ بـ SA ويتكون من 24 خانة.'];
            } elseif ($iban !== self::normalizeIban((string) ($d['iban_confirmation'] ?? ''))) {
                $errors['iban_confirmation'] = ['تأكيد الآيبان ما يطابق الآيبان.'];
            }
            if ($errors) {
                throw ValidationException::withMessages($errors);
            }
            $bank = ['account_holder' => mb_substr(trim($d['account_holder']), 0, 120), 'bank_name' => mb_substr(trim($d['bank_name']), 0, 80),
                'iban' => $iban, 'iban_last4' => substr($iban, -4)];
        }

        return DB::transaction(function () use ($family, $method, $bank, $d, $ip): PartnerSettlementRequest {
            // One request at a time per family, even when two are sent together.
            $family = PartnerFamily::query()->whereKey($family->id)->lockForUpdate()->firstOrFail();
            $name = PartnerFamilyService::displayName($family->partner_account_id);
            abort_unless($family->status === 'active', 403, 'السحب يتفعّل بعد ما يوافق '.$name.' على حسابك.');
            $open = PartnerSettlementRequest::query()->where('partner_family_id', $family->id)
                ->where(fn ($q) => $q->whereIn('status', PartnerSettlementRequest::OPEN)->orWhere('status', 'pending'))->first();
            if ($open !== null) {
                abort(409, 'عندك طلب سحب مفتوح'.($open->number ? " ({$open->number})" : '').'. ينتظر '.$name.'.');
            }
            $b = $this->balances($family);
            if ($b['available'] < $b['minimum']) {
                abort(422, 'الحد الأدنى للسحب '.number_format($b['minimum'], 2).' ر.س، والمتاح لك الحين '.number_format($b['available'], 2).' ر.س.');
            }
            if ($next = $this->finance->familyDues($family)['next_request_at']) {
                abort(409, 'تقدرين تطلبين سحب جديد من '.Carbon::parse($next)->timezone('Asia/Riyadh')->format('Y/m/d H:i').'.');
            }
            $partner = PartnerAccount::query()->findOrFail($family->partner_account_id);
            // The statement reserves exactly the settleable lines behind the available amount.
            $s = $this->finance->settle($partner, null, null, [$family->id], 'طلب سحب من الأسرة', 0, false);
            $due = (float) collect($s->families)->firstWhere('family_id', $family->id)['due'];
            PartnerSettlementAck::query()->create(['partner_settlement_id' => $s->id, 'partner_family_id' => $family->id, 'kind' => 'statement',
                'amount' => $due, 'signature' => $d['signature'], 'signed_at' => now(), 'ip' => $ip]);
            $s->update(['status' => 'families_approved']);
            $count = PartnerSettlementRequest::query()->where('partner_account_id', $partner->id)->whereNotNull('number')->count();
            $r = PartnerSettlementRequest::query()->create([
                'partner_account_id' => $partner->id, 'partner_family_id' => $family->id, 'amount' => $due,
                'note' => isset($d['note']) ? mb_substr(trim((string) $d['note']), 0, 300) : null,
                'status' => 'pending_review', 'partner_settlement_id' => $s->id,
                'number' => sprintf('WD-%d-%05d', $partner->id, $count + 1), 'method' => $method,
                'signature' => $d['signature'], 'signed_at' => now(), 'ip' => $ip,
            ] + $bank);
            $this->audit->log($partner->id, 'withdrawal.requested', ['type' => 'family', 'id' => $family->id, 'name' => $family->owner_name],
                'withdrawal', $r->id, null, ['number' => $r->number, 'amount' => $due, 'method' => $method, 'iban_last4' => $bank['iban_last4'] ?? null], null, $ip);
            $this->notifyPartner($partner, 'طلب سحب مستحقات من '.$family->store_name,
                number_format($due, 2).' ر.س '.($method === 'cash' ? 'نقداً' : 'بتحويل بنكي').' • '.$r->number, $r->id);

            return $r;
        });
    }

    public function approve(PartnerAccount $partner, int $id, array $actor, ?string $pin, ?string $ip): PartnerSettlementRequest
    {
        return DB::transaction(function () use ($partner, $id, $actor, $pin, $ip) {
            $r = $this->find($partner, $id, true);
            abort_unless($r->status === 'pending_review', 409, 'الطلب ما عاد بانتظار المراجعة.');
            $this->settlements->approvePayout($partner, (int) $r->partner_settlement_id, $actor, $pin, $ip);
            $r->update(['status' => 'awaiting_payment', 'reviewed_by_name' => $actor['name'] ?? null, 'reviewed_at' => now()]);
            $this->audit->log($partner->id, 'withdrawal.approved', $actor, 'withdrawal', $r->id, ['status' => 'pending_review'], ['status' => 'awaiting_payment'], null, $ip);
            $this->notify->send($r->partner_family_id, 'withdrawal', 'انعتمد طلب السحب '.$r->number, 'بانتظار الصرف: '.number_format((float) $r->amount, 2).' ر.س.');

            return $r->fresh();
        });
    }

    public function reject(PartnerAccount $partner, int $id, string $reason, array $actor, ?string $ip): PartnerSettlementRequest
    {
        abort_if(mb_strlen(trim($reason)) < 3, 422, 'اكتب سبب الرفض.');

        return DB::transaction(function () use ($partner, $id, $reason, $actor, $ip) {
            $r = $this->find($partner, $id, true);
            abort_unless(in_array($r->status, ['pending_review', 'awaiting_payment'], true), 409, 'ما ينرفض طلب انصرف أو انقفل.');
            $this->settlements->cancel($partner, (int) $r->partner_settlement_id, 'رفض طلب السحب '.$r->number.': '.trim($reason), $actor, $ip);
            $r->refresh()->update(['status' => 'rejected', 'reject_reason' => mb_substr(trim($reason), 0, 300),
                'reviewed_by_name' => $actor['name'] ?? null, 'reviewed_at' => now()]);
            $this->audit->log($partner->id, 'withdrawal.rejected', $actor, 'withdrawal', $r->id, null, ['status' => 'rejected'], $reason, $ip);
            $this->notify->send($r->partner_family_id, 'withdrawal', 'انرفض طلب السحب '.$r->number, trim($reason).' • رجع المبلغ لرصيدك المتاح.');

            return $r->fresh();
        });
    }

    /** Bank: reference + proof. Cash: who received it, and where / note. */
    public function pay(PartnerAccount $partner, int $id, array $d, array $actor, ?string $ip): PartnerSettlementRequest
    {
        return DB::transaction(function () use ($partner, $id, $d, $actor, $ip) {
            $r = $this->find($partner, $id, true);
            abort_unless($r->status === 'awaiting_payment', 409, 'الصرف بعد اعتماد الطلب.');
            $handover = null;
            if ($r->method === 'cash') {
                if (mb_strlen(trim((string) ($d['received_by'] ?? ''))) < 3) {
                    throw ValidationException::withMessages(['received_by' => ['اكتب اسم من استلم المبلغ نقداً.']]);
                }
                $handover = ['received_by' => mb_substr(trim($d['received_by']), 0, 120), 'handed_by' => $actor['name'] ?? null,
                    'place' => isset($d['place']) ? mb_substr(trim((string) $d['place']), 0, 120) : null, 'at' => now()->toIso8601String()];
            }
            $this->settlements->pay($partner, (int) $r->partner_settlement_id, (int) $r->partner_family_id, [
                'amount' => (float) $r->amount, 'method' => $r->method, 'reference' => $d['reference'] ?? null, 'proof' => $d['proof'] ?? null,
                'note' => $handover ? 'استلمه '.$handover['received_by'].($handover['place'] ? ' • '.$handover['place'] : '') : ($d['note'] ?? null),
            ], $actor, $ip);
            $r->update(['status' => 'paid_awaiting_ack', 'cash_handover' => $handover]);
            $this->audit->log($partner->id, 'withdrawal.paid', $actor, 'withdrawal', $r->id, null, ['method' => $r->method, 'reference' => $d['reference'] ?? null], null, $ip);

            return $r->fresh();
        });
    }

    /** The family's final receipt; only then is the request completed (and locked). */
    public function acknowledge(PartnerFamily $family, int $id, string $signature, ?string $ip): PartnerSettlementRequest
    {
        return DB::transaction(function () use ($family, $id, $signature, $ip) {
            $r = PartnerSettlementRequest::query()->where('partner_family_id', $family->id)->whereNotNull('number')->lockForUpdate()->findOrFail($id);
            abort_unless($r->status === 'paid_awaiting_ack', 409, 'إقرار الاستلام بعد ما يوصلك المبلغ.');
            $this->settlements->acknowledgeReceipt($family, (int) $r->partner_settlement_id, $signature, $ip);
            $r->update(['status' => 'completed', 'completed_at' => now()]);
            $this->audit->log($r->partner_account_id, 'withdrawal.completed', ['type' => 'family', 'id' => $family->id, 'name' => $family->owner_name],
                'withdrawal', $r->id, null, ['amount' => (float) $r->amount], null, $ip);

            return $r->fresh();
        });
    }

    public function partnerList(PartnerAccount $partner, ?string $status): array
    {
        $rows = PartnerSettlementRequest::query()->where('partner_account_id', $partner->id)->whereNotNull('number')
            ->when($status, fn ($q) => $q->where('status', $status))->latest('id')->limit(300)->get();
        $names = PartnerFamily::query()->whereIn('id', $rows->pluck('partner_family_id'))->pluck('store_name', 'id');

        return $rows->map(fn ($r) => $this->payload($r, true) + ['family' => $names[$r->partner_family_id] ?? '—'])->values()->all();
    }

    public function find(PartnerAccount $partner, int $id, bool $lock = false): PartnerSettlementRequest
    {
        return PartnerSettlementRequest::query()->where('partner_account_id', $partner->id)->whereNotNull('number')
            ->when($lock, fn ($q) => $q->lockForUpdate())->findOrFail($id);
    }

    public function payload(PartnerSettlementRequest $r, bool $forPartner): array
    {
        $payout = PartnerSettlementPayout::query()->where('partner_settlement_id', $r->partner_settlement_id)
            ->where('partner_family_id', $r->partner_family_id)->first();

        return [
            'id' => $r->id, 'number' => $r->number, 'status' => $r->status, 'amount' => (float) $r->amount, 'method' => $r->method,
            'family_id' => $r->partner_family_id, 'settlement_id' => $r->partner_settlement_id,
            'bank' => $r->method === 'bank_transfer' ? ['account_holder' => $r->account_holder, 'bank_name' => $r->bank_name,
                // The partner needs the full IBAN to transfer; the family sees it masked.
                'iban' => $forPartner && in_array($r->status, ['pending_review', 'awaiting_payment'], true) ? $r->iban : self::mask($r->iban_last4)] : null,
            'note' => $r->note, 'requested_at' => $r->created_at?->toIso8601String(), 'signed_at' => $r->signed_at?->toIso8601String(),
            'reviewed_by' => $r->reviewed_by_name, 'reviewed_at' => $r->reviewed_at?->toIso8601String(), 'reject_reason' => $r->reject_reason,
            'payout' => $payout ? ['method' => $payout->method, 'reference' => $payout->reference, 'paid_at' => $payout->paid_at?->toIso8601String(),
                'has_proof' => (bool) $payout->proof_sha256, 'handover' => $r->cash_handover] : null,
            'completed_at' => $r->completed_at?->toIso8601String(),
        ];
    }

    public static function mask(?string $last4): ?string
    {
        return $last4 ? 'SA** **** **** **** **** '.$last4 : null;
    }

    public static function normalizeIban(string $iban): string
    {
        $map = ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9'];

        return strtoupper(preg_replace('/\s+/', '', strtr($iban, $map)));
    }

    /** Saudi IBAN: SA + 22 digits, ISO 13616 mod-97 check. */
    public static function validIban(string $iban): bool
    {
        if (! preg_match('/^SA\d{22}$/', $iban)) {
            return false;
        }
        $moved = substr($iban, 4).substr($iban, 0, 4);
        $digits = preg_replace_callback('/[A-Z]/', fn ($m) => (string) (ord($m[0]) - 55), $moved);
        $rem = 0;
        foreach (str_split($digits, 7) as $chunk) {
            $rem = (int) ($rem.$chunk) % 97;
        }

        return $rem === 1;
    }

    private function notifyPartner(PartnerAccount $partner, string $title, string $body, int $id): void
    {
        try {
            foreach (\App\Models\AppProfile::query()->where('productive_family_id', $partner->productive_family_id)->pluck('user_id') as $userId) {
                DB::table('in_app_notifications')->insertOrIgnore([
                    'user_id' => $userId, 'type' => 'transactional', 'locale' => 'ar', 'title' => $title, 'body' => mb_substr($body, 0, 1000),
                    'data' => json_encode(['withdrawal_id' => $id, 'open' => 'partner_withdrawals'], JSON_UNESCAPED_UNICODE),
                    'idempotency_key' => hash('sha256', 'partner-withdrawal|'.$id.'|'.$userId), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
