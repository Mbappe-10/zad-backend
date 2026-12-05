<?php

namespace App\Services\Partners;

use App\Models\PartnerAccount;
use App\Models\PartnerFamily;
use App\Models\PartnerSettlement;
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

    /** Requests that still hold part of the family's due (not rejected, not yet netted by a statement). */
    public const HOLDING = ['pending_review', 'awaiting_payment', 'paid_awaiting_ack', 'completed'];

    /**
     * The family's dues come from the settlement ledger only: settleable lines not yet in a statement.
     * Every withdrawal still holding (open, paid or completed and not yet netted by a statement) is taken off it,
     * so a riyal is never requested or paid twice.
     */
    public function balances(PartnerFamily $family): array
    {
        $partner = PartnerAccount::query()->findOrFail($family->partner_account_id);
        $settleable = round((float) $this->finance->ledger($partner, null, null, [$family->id], true, true)->sum('due'), 2);
        $unpaid = round((float) $this->finance->ledger($partner, null, null, [$family->id], true)->sum('due'), 2);
        $holding = PartnerSettlementRequest::query()->where('partner_family_id', $family->id)->whereNotNull('number')
            ->whereNull('absorbed_settlement_id')->whereIn('status', self::HOLDING);
        $reserved = (float) (clone $holding)->whereIn('status', ['pending_review', 'awaiting_payment'])->sum('amount');
        $withdrawn = (float) (clone $holding)->whereIn('status', ['paid_awaiting_ack', 'completed'])->sum('amount');
        $paid = (float) PartnerSettlementPayout::query()->where('partner_family_id', $family->id)->sum('amount')
            + (float) PartnerSettlementRequest::query()->where('partner_family_id', $family->id)->whereIn('status', ['paid_awaiting_ack', 'completed'])->sum('amount');

        return [
            'available' => round(max(0, $settleable - $reserved - $withdrawn), 2),
            'pending' => round(max(0, $unpaid - $settleable) + $reserved, 2),
            'reserved' => round($reserved, 2),
            'paid' => round($paid, 2),
            'minimum' => self::minimum($partner),
            'methods' => array_keys(array_filter(['cash' => (bool) $partner->withdrawal_cash_enabled, 'bank_transfer' => (bool) $partner->withdrawal_bank_enabled])),
        ];
    }

    /** Withdrawn but not yet netted by a statement, per family (used by PartnerFinanceService::settle). */
    public static function unabsorbed(int $familyId): float
    {
        return (float) PartnerSettlementRequest::query()->where('partner_family_id', $familyId)->whereNotNull('number')
            ->whereNull('absorbed_settlement_id')->whereIn('status', ['paid_awaiting_ack', 'completed'])->sum('amount');
    }

    public static function hasOpen(int $familyId): bool
    {
        return PartnerSettlementRequest::query()->where('partner_family_id', $familyId)->whereNotNull('number')
            ->whereIn('status', ['pending_review', 'awaiting_payment'])->exists();
    }

    /** The family's totals from the ledger, frozen on the request for the partner's review and the receipt. */
    public function totals(PartnerFamily $family): array
    {
        $partner = PartnerAccount::query()->findOrFail($family->partner_account_id);
        $all = \Illuminate\Support\Facades\DB::query()->fromSub($this->finance->ledger($partner, null, null, [$family->id], false), 'l');
        $t = (clone $all)->selectRaw("COALESCE(SUM(CASE WHEN kind = 'sale' THEN sales ELSE 0 END),0) as sales,
            COUNT(DISTINCT CASE WHEN kind = 'sale' THEN doc_id END) as invoices, COALESCE(SUM(CASE WHEN kind = 'sale' THEN qty ELSE 0 END),0) as qty,
            COALESCE(SUM(CASE WHEN kind = 'return' THEN 0 - sales ELSE 0 END),0) as returns, COALESCE(SUM(commission),0) as commission,
            COALESCE(SUM(due),0) as due, MIN(at) as first_at, MAX(at) as last_at")->first();

        return ['sales' => round((float) $t->sales, 2), 'invoices' => (int) $t->invoices, 'qty' => (int) $t->qty,
            'returns' => round((float) $t->returns, 2), 'commission' => round((float) $t->commission, 2), 'due' => round((float) $t->due, 2),
            'from' => $t->first_at ? substr((string) $t->first_at, 0, 10) : null, 'to' => $t->last_at ? substr((string) $t->last_at, 0, 10) : null];
    }

    public function familyOverview(PartnerFamily $family): array
    {
        return $this->balances($family) + [
            'requests' => PartnerSettlementRequest::query()->where('partner_family_id', $family->id)->whereNotNull('number')
                ->latest('id')->limit(100)->get()->map(fn ($r) => $this->payload($r, false))->values()->all(),
            'next_request_at' => $this->nextAt($family)?->toIso8601String(),
        ];
    }

    /** The partner's own wait between requests (rejected or cancelled requests don't count). */
    public function nextAt(PartnerFamily $family): ?Carbon
    {
        $days = (int) PartnerAccount::query()->whereKey($family->partner_account_id)->value('withdrawal_wait_days');
        $last = PartnerSettlementRequest::query()->where('partner_family_id', $family->id)->whereNotIn('status', ['cancelled', 'rejected'])->max('created_at');
        $next = $last ? Carbon::parse($last)->addDays($days) : null;

        return $next && $next->isFuture() ? $next : null;
    }

    public function request(PartnerFamily $family, array $d, ?string $ip): PartnerSettlementRequest
    {
        PartnerSettlementService::signature((string) ($d['signature'] ?? ''));
        $partner = PartnerAccount::query()->findOrFail($family->partner_account_id);
        $method = $d['method'] ?? null;
        $enabled = ['cash' => (bool) $partner->withdrawal_cash_enabled, 'bank_transfer' => (bool) $partner->withdrawal_bank_enabled];
        if (! in_array($method, ['cash', 'bank_transfer'], true) || ! $enabled[$method]) {
            throw ValidationException::withMessages(['method' => ['طريقة الاستلام هذي غير متاحة عند '.PartnerFamilyService::displayName($partner).'.']]);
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
            $cert = self::certificate($d['iban_certificate'] ?? null);
            if ($cert === null) {
                $errors['iban_certificate'] = ['أرفقي شهادة الآيبان: صورة JPG أو PNG أو ملف PDF، حتى 5 ميجا.'];
            }
            if ($errors) {
                throw ValidationException::withMessages($errors);
            }
            $bank = ['account_holder' => mb_substr(trim($d['account_holder']), 0, 120), 'bank_name' => mb_substr(trim($d['bank_name']), 0, 80),
                'iban' => $iban, 'iban_last4' => substr($iban, -4),
                'iban_certificate' => $d['iban_certificate'], 'iban_certificate_mime' => $cert['mime'], 'iban_certificate_sha256' => $cert['sha256']];
        }

        return DB::transaction(function () use ($family, $partner, $method, $bank, $d, $ip): PartnerSettlementRequest {
            // The partner row serialises numbering; the family row serialises its balance.
            PartnerAccount::query()->whereKey($partner->id)->lockForUpdate()->first();
            $family = PartnerFamily::query()->whereKey($family->id)->lockForUpdate()->firstOrFail();
            $name = PartnerFamilyService::displayName($partner);
            abort_unless($family->status === 'active', 403, 'السحب يتفعّل بعد ما يوافق '.$name.' على حسابك.');
            $open = PartnerSettlementRequest::query()->where('partner_family_id', $family->id)
                ->where(fn ($q) => $q->whereIn('status', ['pending_review', 'awaiting_payment'])->orWhere('status', 'pending'))->first();
            if ($open !== null) {
                abort(409, 'عندك طلب سحب مفتوح'.($open->number ? " ({$open->number})" : '').'. ينتظر '.$name.'.');
            }
            $b = $this->balances($family);
            $amount = ! empty($d['full']) ? $b['available'] : round((float) ($d['amount'] ?? 0), 2);
            if ($amount < $b['minimum']) {
                abort(422, 'الحد الأدنى للسحب '.number_format($b['minimum'], 2).' ر.س.');
            }
            if ($amount > $b['available']) {
                abort(422, 'المبلغ أكبر من المتاح لك: '.number_format($b['available'], 2).' ر.س.');
            }
            $last = PartnerSettlementRequest::query()->where('partner_family_id', $family->id)->whereNotIn('status', ['cancelled', 'rejected'])->max('created_at');
            if ($last && ($next = Carbon::parse($last)->addDays((int) $partner->withdrawal_wait_days))->isFuture()) {
                abort(409, 'تقدرين تطلبين سحب جديد من '.$next->timezone('Asia/Riyadh')->format('Y/m/d H:i').'.');
            }
            $seq = PartnerSettlementRequest::query()->where('partner_account_id', $partner->id)->whereNotNull('number')->count() + 1;
            $r = PartnerSettlementRequest::query()->create([
                'partner_account_id' => $partner->id, 'partner_family_id' => $family->id, 'amount' => $amount,
                'note' => isset($d['note']) ? mb_substr(trim((string) $d['note']), 0, 300) : null, 'status' => 'pending_review',
                'number' => sprintf('WD-%d-%05d', $partner->id, $seq), 'method' => $method,
                'signature' => $d['signature'], 'signed_at' => now(), 'ip' => $ip,
                'available_before' => $b['available'], 'snapshot' => $this->totals($family) + ['paid_before' => $b['paid'], 'reserved_before' => $b['reserved']],
            ] + $bank);
            $this->audit->log($partner->id, 'withdrawal.requested', ['type' => 'family', 'id' => $family->id, 'name' => $family->owner_name],
                'withdrawal', $r->id, null, ['number' => $r->number, 'amount' => $amount, 'available_before' => $b['available'], 'method' => $method,
                    'iban_last4' => $bank['iban_last4'] ?? null, 'iban_certificate_sha256' => $bank['iban_certificate_sha256'] ?? null], null, $ip);
            if ($partner->withdrawal_notifications) {
                $this->notifyPartner($partner, 'طلب سحب مستحقات من '.$family->store_name,
                    number_format($amount, 2).' ر.س '.($method === 'cash' ? 'نقداً' : 'بتحويل بنكي').' • '.$r->number, $r->id);
            }

            return $r;
        });
    }

    /** IBAN certificate: JPG, PNG or PDF data URL up to 5 MB, checked by its real bytes. */
    public static function certificate(?string $dataUrl): ?array
    {
        if (! is_string($dataUrl) || strlen($dataUrl) > 7_000_000 || ! preg_match('#^data:(image/png|image/jpeg|application/pdf);base64,([A-Za-z0-9+/=]+)$#', $dataUrl, $m)) {
            return null;
        }
        $bytes = base64_decode($m[2], true);
        if ($bytes === false || strlen($bytes) > 5 * 1024 * 1024 || strlen($bytes) < 8) {
            return null;
        }
        $ok = match ($m[1]) {
            'image/png' => str_starts_with($bytes, "\x89PNG\r\n\x1a\n") && @getimagesizefromstring($bytes) !== false,
            'image/jpeg' => str_starts_with($bytes, "\xFF\xD8\xFF") && @getimagesizefromstring($bytes) !== false,
            default => str_starts_with($bytes, '%PDF-') && str_contains(substr($bytes, -2048), '%%EOF'),
        };

        return $ok ? ['mime' => $m[1], 'sha256' => hash('sha256', $bytes)] : null;
    }

    /**
     * After the decision the temporary certificate is erased (its hash, the match result and the reviewer stay in the audit).
     * Kept only under a retention hold (dispute / legal need). Retried by partners:purge-iban-certificates when it fails.
     */
    public function purgeCertificate(PartnerSettlementRequest $r): bool
    {
        if ($r->iban_certificate_deleted_at !== null || $r->retention_hold || ! in_array($r->status, ['awaiting_payment', 'paid_awaiting_ack', 'completed', 'rejected'], true)) {
            return false;
        }
        try {
            PartnerSettlementRequest::query()->whereKey($r->id)->update(['iban_certificate' => null, 'iban_certificate_deleted_at' => now(), 'updated_at' => now()]);
            $this->audit->log($r->partner_account_id, 'withdrawal.iban_certificate_erased', ['type' => 'system', 'id' => null, 'name' => 'ZAD Sync'],
                'withdrawal', $r->id, null, ['sha256' => $r->iban_certificate_sha256, 'match' => $r->iban_certificate_match]);

            return true;
        } catch (\Throwable $e) {
            PartnerSettlementRequest::query()->whereKey($r->id)->increment('iban_certificate_delete_attempts');
            report($e);

            return false;
        }
    }

    public function purgeDue(): int
    {
        $n = 0;
        foreach (PartnerSettlementRequest::query()->whereNotNull('iban_certificate_sha256')->whereNull('iban_certificate_deleted_at')
            ->where('retention_hold', false)->whereIn('status', ['awaiting_payment', 'paid_awaiting_ack', 'completed', 'rejected'])->get() as $r) {
            $n += $this->purgeCertificate($r) ? 1 : 0;
        }

        return $n;
    }

    public function approve(PartnerAccount $partner, int $id, array $actor, ?string $pin, ?string $ip, ?bool $certificateMatch = null): PartnerSettlementRequest
    {
        $r = DB::transaction(function () use ($partner, $id, $actor, $pin, $ip, $certificateMatch) {
            $r = $this->find($partner, $id, true);
            abort_unless($r->status === 'pending_review', 409, 'الطلب ما عاد بانتظار المراجعة.');
            if ($r->method === 'bank_transfer' && $certificateMatch !== true) {
                throw ValidationException::withMessages(['certificate_match' => ['طابق شهادة الآيبان مع الاسم والآيبان قبل الاعتماد.']]);
            }
            if ((float) $r->amount > PartnerSettlementService::verifyAbove()) {
                $store = \App\Models\Store::query()->where('productive_family_id', $partner->productive_family_id)->first();
                $owner = $store ? \App\Models\CashierStaff::query()->where('store_id', $store->id)->where('role', 'owner')->first() : null;
                if (! $pin || ! $owner?->pin_hash || ! \Illuminate\Support\Facades\Hash::check($pin, $owner->pin_hash)) {
                    throw ValidationException::withMessages(['pin' => ['المبلغ كبير: اكتب رمز الكاشير الصحيح للاعتماد.']]);
                }
            }
            $r->update(['status' => 'awaiting_payment', 'reviewed_by_name' => $actor['name'] ?? null, 'reviewed_at' => now()]
                + ($r->method === 'bank_transfer' ? ['iban_certificate_match' => true, 'iban_certificate_reviewed_by' => $actor['name'] ?? null, 'iban_certificate_reviewed_at' => now()] : []));
            $this->audit->log($partner->id, 'withdrawal.approved', $actor, 'withdrawal', $r->id, ['status' => 'pending_review'],
                ['status' => 'awaiting_payment', 'iban_certificate_sha256' => $r->iban_certificate_sha256, 'certificate_match' => $r->iban_certificate_match], null, $ip);
            $this->notify->send($r->partner_family_id, 'withdrawal', 'انعتمد طلب السحب '.$r->number, 'بانتظار الصرف: '.number_format((float) $r->amount, 2).' ر.س.');

            return $r->fresh();
        });
        $this->purgeCertificate($r);

        return $r->fresh();
    }

    public function reject(PartnerAccount $partner, int $id, string $reason, array $actor, ?string $ip, ?bool $certificateMatch = null): PartnerSettlementRequest
    {
        abort_if(mb_strlen(trim($reason)) < 3, 422, 'اكتب سبب الرفض.');
        $r = DB::transaction(function () use ($partner, $id, $reason, $actor, $ip, $certificateMatch) {
            $r = $this->find($partner, $id, true);
            abort_unless(in_array($r->status, ['pending_review', 'awaiting_payment'], true), 409, 'ما ينرفض طلب انصرف أو انقفل.');
            $r->update(['status' => 'rejected', 'reject_reason' => mb_substr(trim($reason), 0, 300), 'reviewed_by_name' => $actor['name'] ?? null, 'reviewed_at' => now()]
                + ($r->method === 'bank_transfer' && $r->iban_certificate_reviewed_at === null
                    ? ['iban_certificate_match' => $certificateMatch, 'iban_certificate_reviewed_by' => $actor['name'] ?? null, 'iban_certificate_reviewed_at' => now()] : []));
            $this->audit->log($partner->id, 'withdrawal.rejected', $actor, 'withdrawal', $r->id, null,
                ['status' => 'rejected', 'iban_certificate_sha256' => $r->iban_certificate_sha256, 'certificate_match' => $r->iban_certificate_match], $reason, $ip);
            $this->notify->send($r->partner_family_id, 'withdrawal', 'انرفض طلب السحب '.$r->number, trim($reason).' • رجع المبلغ لرصيدك المتاح.');

            return $r->fresh();
        });
        $this->purgeCertificate($r);

        return $r->fresh();
    }

    /** Bank: reference + proof of transfer (kept for good). Cash: who received it, and where. Recorded on the request itself. */
    public function pay(PartnerAccount $partner, int $id, array $d, array $actor, ?string $ip): PartnerSettlementRequest
    {
        return DB::transaction(function () use ($partner, $id, $d, $actor, $ip) {
            $r = $this->find($partner, $id, true);
            abort_unless($r->status === 'awaiting_payment', 409, 'الصرف بعد اعتماد الطلب.');
            $handover = null;
            $proof = $d['proof'] ?? null;
            $sha = null;
            if ($r->method === 'cash') {
                if (mb_strlen(trim((string) ($d['received_by'] ?? ''))) < 3) {
                    throw ValidationException::withMessages(['received_by' => ['اكتب اسم من استلم المبلغ نقداً.']]);
                }
                $handover = ['received_by' => mb_substr(trim($d['received_by']), 0, 120), 'handed_by' => $actor['name'] ?? null,
                    'place' => isset($d['place']) ? mb_substr(trim((string) $d['place']), 0, 120) : null, 'at' => now()->toIso8601String()];
            } else {
                if (blank($d['reference'] ?? null) || ($c = self::certificate($proof)) === null) {
                    throw ValidationException::withMessages(['reference' => ['التحويل يحتاج رقم الحوالة وإثبات التحويل (صورة أو PDF).']]);
                }
                $sha = $c['sha256'];
            }
            $r->update(['status' => 'paid_awaiting_ack', 'cash_handover' => $handover, 'payout_reference' => $d['reference'] ?? null,
                'payout_proof' => $handover ? null : $proof, 'payout_proof_sha256' => $sha, 'paid_at' => now(), 'paid_by_name' => $actor['name'] ?? null]);
            $this->audit->log($partner->id, 'withdrawal.paid', $actor, 'withdrawal', $r->id, null,
                ['method' => $r->method, 'amount' => (float) $r->amount, 'reference' => $d['reference'] ?? null, 'proof_sha256' => $sha], null, $ip);
            $this->notify->send($r->partner_family_id, 'withdrawal', 'انصرف لك '.number_format((float) $r->amount, 2).' ر.س',
                'طلب '.$r->number.'. افتحي «مستحقاتي» ووقّعي إقرار الاستلام.');

            return $r->fresh();
        });
    }

    /** The family's final receipt; only then is the request completed (and locked). */
    public function acknowledge(PartnerFamily $family, int $id, string $signature, ?string $ip): PartnerSettlementRequest
    {
        PartnerSettlementService::signature($signature);

        return DB::transaction(function () use ($family, $id, $signature, $ip) {
            $r = PartnerSettlementRequest::query()->where('partner_family_id', $family->id)->whereNotNull('number')->lockForUpdate()->findOrFail($id);
            abort_unless($r->status === 'paid_awaiting_ack', 409, 'إقرار الاستلام بعد ما يوصلك المبلغ.');
            $r->update(['status' => 'completed', 'completed_at' => now(),
                'snapshot' => ($r->snapshot ?? []) + ['receipt_signature' => $signature, 'receipt_signed_at' => now()->toIso8601String(), 'receipt_ip' => $ip]]);
            $this->audit->log($r->partner_account_id, 'withdrawal.completed', ['type' => 'family', 'id' => $family->id, 'name' => $family->owner_name],
                'withdrawal', $r->id, null, ['amount' => (float) $r->amount], null, $ip);

            return $r->fresh();
        });
    }

    /** Everything the partner reviews on one request, from the records. */
    public function detail(PartnerAccount $partner, int $id): array
    {
        $r = $this->find($partner, $id);
        $family = PartnerFamily::query()->findOrFail($r->partner_family_id);
        $snap = $r->snapshot ?? [];

        return $this->payload($r, true) + [
            'family' => ['id' => $family->id, 'store_name' => $family->store_name, 'owner_name' => $family->owner_name, 'phone' => $family->phone,
                'fl_number' => $family->fl_number, 'vat_number' => $family->vat_number, 'status' => $family->status],
            'at_request' => [
                'sales' => $snap['sales'] ?? null, 'invoices' => $snap['invoices'] ?? null, 'qty' => $snap['qty'] ?? null,
                'returns' => $snap['returns'] ?? null, 'commission' => $snap['commission'] ?? null, 'due' => $snap['due'] ?? null,
                'paid_before' => $snap['paid_before'] ?? null, 'reserved_before' => $snap['reserved_before'] ?? null,
                'available_before' => (float) $r->available_before, 'requested' => (float) $r->amount,
                'remaining_after' => round((float) $r->available_before - (float) $r->amount, 2),
            ],
            'now' => $this->totals($family) + $this->balances($family),
            'certificate' => $r->method === 'bank_transfer' ? [
                'available' => $r->iban_certificate_deleted_at === null && $r->getRawOriginal('iban_certificate') !== null,
                'mime' => $r->iban_certificate_mime, 'sha256' => $r->iban_certificate_sha256, 'match' => $r->iban_certificate_match,
                'reviewed_by' => $r->iban_certificate_reviewed_by, 'reviewed_at' => $r->iban_certificate_reviewed_at?->toIso8601String(),
                'erased_at' => $r->iban_certificate_deleted_at?->toIso8601String(),
            ] : null,
        ];
    }

    /** The certificate itself, to the partner, only while the request is under review. */
    public function certificateFile(PartnerAccount $partner, int $id): array
    {
        $r = $this->find($partner, $id);
        abort_unless($r->status === 'pending_review' && $r->iban_certificate_deleted_at === null && $r->iban_certificate, 410, 'انتهت مراجعة الشهادة وانحذفت.');
        preg_match('#^data:([a-z/]+);base64,(.+)$#', (string) $r->iban_certificate, $m);

        return ['mime' => $m[1], 'bytes' => base64_decode($m[2])];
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

        return [
            'id' => $r->id, 'number' => $r->number, 'status' => $r->status, 'amount' => (float) $r->amount, 'method' => $r->method,
            'family_id' => $r->partner_family_id,
            'bank' => $r->method === 'bank_transfer' ? ['account_holder' => $r->account_holder, 'bank_name' => $r->bank_name,
                // The partner needs the full IBAN to transfer; the family sees it masked.
                'iban' => $forPartner && in_array($r->status, ['pending_review', 'awaiting_payment'], true) ? $r->iban : self::mask($r->iban_last4)] : null,
            'note' => $r->note, 'requested_at' => $r->created_at?->toIso8601String(), 'signed_at' => $r->signed_at?->toIso8601String(),
            'reviewed_by' => $r->reviewed_by_name, 'reviewed_at' => $r->reviewed_at?->toIso8601String(), 'reject_reason' => $r->reject_reason,
            'available_before' => $r->available_before !== null ? (float) $r->available_before : null,
            'payout' => $r->paid_at ? ['method' => $r->method, 'reference' => $r->payout_reference, 'paid_at' => $r->paid_at->toIso8601String(),
                'by' => $r->paid_by_name, 'has_proof' => (bool) $r->payout_proof_sha256, 'handover' => $r->cash_handover] : null,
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
