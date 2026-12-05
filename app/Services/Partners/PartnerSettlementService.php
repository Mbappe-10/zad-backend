<?php

namespace App\Services\Partners;

use App\Models\CashierStaff;
use App\Models\PartnerAccount;
use App\Models\PartnerFamily;
use App\Models\PartnerReturnItem;
use App\Models\PartnerSaleItem;
use App\Models\PartnerSettlement;
use App\Models\PartnerSettlementAck;
use App\Models\PartnerSettlementPayout;
use App\Models\PartnerSettlementRequest;
use App\Models\Store;
use App\Services\App\PlatformOperationGate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * The settlement workflow after the statement is drawn (PartnerFinanceService::settle):
 *   1. each family reviews its statement and approves it (signature) or disputes it (reason);
 *   2. the partner approves the payout (its cashier PIN above the verification amount);
 *   3. the partner pays each family (cash or bank transfer, reference, proof);
 *   4. each family signs that it received the money.
 * Approving a statement is not a receipt. Cancelling before any payout releases the lines; nothing is deleted.
 */
class PartnerSettlementService
{
    public function __construct(
        private readonly PartnerFinanceAuditor $audit,
        private readonly PartnerFamilyNotifier $notify,
    ) {}

    public static function verifyAbove(): float
    {
        return (float) app(PlatformOperationGate::class)->number('partners', 'payoutVerifyAboveSar', 2000);
    }

    public static function requestWaitDays(): int
    {
        return (int) app(PlatformOperationGate::class)->number('partners', 'settlementRequestWaitDays', 5);
    }

    private function settlementFor(int $partnerId, int $id, bool $lock = false): PartnerSettlement
    {
        return PartnerSettlement::query()->whereKey($id)->where('partner_account_id', $partnerId)
            ->when($lock, fn ($q) => $q->lockForUpdate())->firstOrFail();
    }

    private function mine(PartnerSettlement $s, int $familyId): array
    {
        $mine = collect($s->families)->firstWhere('family_id', $familyId);
        abort_unless($mine !== null, 404);

        return $mine;
    }

    public static function signature(string $png): void
    {
        if (! preg_match('#^data:image/png;base64,[A-Za-z0-9+/=]{100,}$#', $png) || strlen($png) > 400_000) {
            throw ValidationException::withMessages(['signature' => ['التوقيع غير صالح. وقّعي مرة ثانية.']]);
        }
    }

    private function familyActor(PartnerFamily $f): array
    {
        return ['type' => 'family', 'id' => $f->id, 'name' => $f->store_name];
    }

    /** Step 1: the family approves its statement. When every family approved, the payout can be approved. */
    public function approveStatement(PartnerFamily $family, int $id, string $signature, ?string $ip): PartnerSettlement
    {
        self::signature($signature);

        return DB::transaction(function () use ($family, $id, $signature, $ip): PartnerSettlement {
            $s = $this->settlementFor($family->partner_account_id, $id, true);
            $mine = $this->mine($s, $family->id);
            abort_unless(in_array($s->status, ['awaiting_families', 'disputed'], true), 409, 'هذا الكشف ما عاد بانتظار موافقتك.');
            PartnerSettlementAck::query()->updateOrCreate(
                ['partner_settlement_id' => $s->id, 'partner_family_id' => $family->id, 'kind' => 'statement'],
                ['amount' => $mine['due'], 'signature' => $signature, 'signed_at' => now(), 'ip' => $ip, 'dispute_reason' => null],
            );
            $this->refreshStatementStatus($s);
            $this->audit->log($s->partner_account_id, 'settlement.statement_approved', $this->familyActor($family), 'partner_settlement', $s->id,
                null, ['amount' => $mine['due']], null, $ip);

            return $s->fresh();
        });
    }

    /** Step 1, the other way: the family disputes its statement with a reason. */
    public function disputeStatement(PartnerFamily $family, int $id, string $reason, ?string $ip): PartnerSettlement
    {
        abort_if(trim($reason) === '', 422, 'اكتبي سبب الاعتراض.');

        return DB::transaction(function () use ($family, $id, $reason, $ip): PartnerSettlement {
            $s = $this->settlementFor($family->partner_account_id, $id, true);
            $mine = $this->mine($s, $family->id);
            abort_unless(in_array($s->status, ['awaiting_families', 'disputed'], true), 409, 'هذا الكشف ما عاد بانتظار موافقتك.');
            PartnerSettlementAck::query()->updateOrCreate(
                ['partner_settlement_id' => $s->id, 'partner_family_id' => $family->id, 'kind' => 'statement'],
                ['amount' => $mine['due'], 'signature' => '', 'signed_at' => now(), 'ip' => $ip, 'dispute_reason' => mb_substr(trim($reason), 0, 300)],
            );
            $s->update(['status' => 'disputed']);
            $this->audit->log($s->partner_account_id, 'settlement.statement_disputed', $this->familyActor($family), 'partner_settlement', $s->id,
                null, ['amount' => $mine['due']], $reason, $ip);

            return $s->fresh();
        });
    }

    private function refreshStatementStatus(PartnerSettlement $s): void
    {
        $acks = PartnerSettlementAck::query()->where('partner_settlement_id', $s->id)->where('kind', 'statement')->get();
        $families = collect($s->families)->pluck('family_id');
        if ($acks->whereNotNull('dispute_reason')->isNotEmpty()) {
            $s->update(['status' => 'disputed']);
        } elseif ($families->every(fn ($id) => $acks->where('partner_family_id', $id)->whereNull('dispute_reason')->isNotEmpty())) {
            $s->update(['status' => 'families_approved']);
        } else {
            $s->update(['status' => 'awaiting_families']);
        }
    }

    /** Step 2: the partner approves the payout. Above the verification amount its cashier PIN is required. */
    public function approvePayout(PartnerAccount $partner, int $id, array $actor, ?string $pin, ?string $ip): PartnerSettlement
    {
        return DB::transaction(function () use ($partner, $id, $actor, $pin, $ip): PartnerSettlement {
            $s = $this->settlementFor($partner->id, $id, true);
            abort_unless($s->status === 'families_approved', 409, 'الاعتماد بعد موافقة كل الأسر على الكشف.');
            if ((float) $s->family_total > self::verifyAbove()) {
                $store = Store::query()->where('productive_family_id', $partner->productive_family_id)->first();
                $owner = $store ? CashierStaff::query()->where('store_id', $store->id)->where('role', 'owner')->first() : null;
                if (! $pin || ! $owner?->pin_hash || ! Hash::check($pin, $owner->pin_hash)) {
                    throw ValidationException::withMessages(['pin' => ['المبلغ فوق '.number_format(self::verifyAbove()).' ر.س: اكتب رمز الكاشير الصحيح للاعتماد.']]);
                }
            }
            $s->update(['status' => 'approved', 'approved_by' => $actor['id'] ?? null, 'approved_by_name' => $actor['name'] ?? null, 'approved_at' => now()]);
            $this->audit->log($partner->id, 'settlement.payout_approved', $actor, 'partner_settlement', $s->id, null,
                ['total' => (float) $s->family_total, 'verified_with_pin' => (float) $s->family_total > self::verifyAbove()], null, $ip);

            return $s->fresh();
        });
    }

    /** Step 3: the partner pays one family, exactly its due, with method, reference and proof. */
    public function pay(PartnerAccount $partner, int $id, int $familyId, array $data, array $actor, ?string $ip): PartnerSettlementPayout
    {
        return DB::transaction(function () use ($partner, $id, $familyId, $data, $actor, $ip): PartnerSettlementPayout {
            $s = $this->settlementFor($partner->id, $id, true);
            abort_unless(in_array($s->status, ['approved', 'partially_paid'], true), 409, 'الصرف بعد اعتماد التسوية.');
            $mine = $this->mine($s, $familyId);
            abort_if(PartnerSettlementPayout::query()->where('partner_settlement_id', $s->id)->where('partner_family_id', $familyId)->exists(),
                409, 'هذه الأسرة انصرف لها مبلغ هذه التسوية من قبل.');
            if ((int) round((float) $data['amount'] * 100) !== (int) round((float) $mine['due'] * 100)) {
                throw ValidationException::withMessages(['amount' => ['المبلغ لازم يساوي مستحق الأسرة في الكشف: '.number_format((float) $mine['due'], 2).' ر.س.']]);
            }
            $proof = $data['proof'] ?? null;
            if ($data['method'] === 'bank_transfer' && (blank($data['reference'] ?? null) || blank($proof))) {
                throw ValidationException::withMessages(['reference' => ['التحويل البنكي يحتاج رقم الحوالة وصورة أو PDF الإثبات.']]);
            }
            $sha = null;
            if ($proof) {
                if (! preg_match('#^data:(image/(png|jpeg)|application/pdf);base64,([A-Za-z0-9+/=]+)$#', $proof, $m) || strlen($proof) > 4_500_000) {
                    throw ValidationException::withMessages(['proof' => ['الإثبات صورة أو PDF، حتى 3 ميجا تقريباً.']]);
                }
                $sha = hash('sha256', (string) base64_decode($m[3], true));
            }
            $payout = PartnerSettlementPayout::query()->create([
                'partner_settlement_id' => $s->id, 'partner_family_id' => $familyId, 'method' => $data['method'],
                'reference' => $data['reference'] ?? null, 'amount' => $mine['due'], 'paid_at' => $data['paid_at'] ?? now(),
                'proof' => $proof, 'proof_sha256' => $sha, 'note' => $data['note'] ?? null,
                'executed_by' => $actor['id'] ?? null, 'executed_by_name' => $actor['name'] ?? null,
            ]);
            $paid = PartnerSettlementPayout::query()->where('partner_settlement_id', $s->id)->count();
            $s->update(['status' => $paid >= count($s->families) ? 'paid' : 'partially_paid']);
            $this->audit->log($partner->id, 'settlement.paid', $actor, 'partner_settlement', $s->id, null, [
                'family_id' => $familyId, 'amount' => (float) $mine['due'], 'method' => $data['method'],
                'reference' => $data['reference'] ?? null, 'proof_sha256' => $sha,
            ], null, $ip);
            $this->notify->send($familyId, 'settlement_paid', 'انصرف لك '.number_format((float) $mine['due'], 2).' ر.س',
                "تسوية {$s->number} ".($data['method'] === 'cash' ? 'نقداً' : 'بتحويل بنكي').'. افتحي «مستحقاتي» ووقّعي إقرار الاستلام.');

            return $payout;
        });
    }

    /** Step 4: the family signs that the money reached it. Only after its payout. */
    public function acknowledgeReceipt(PartnerFamily $family, int $id, string $signature, ?string $ip): PartnerSettlementAck
    {
        self::signature($signature);
        $s = $this->settlementFor($family->partner_account_id, $id);
        $mine = $this->mine($s, $family->id);
        $payout = PartnerSettlementPayout::query()->where('partner_settlement_id', $s->id)->where('partner_family_id', $family->id)->first();
        // Settlements from before the payout step were recorded as paid by the partner.
        // A legacy record has no payout evidence: the family's own signed receipt is what confirms it.
        abort_unless($payout !== null || $s->status === 'legacy_unverified', 409, 'إقرار الاستلام بعد ما يصرف لك '.PartnerFamilyService::displayName($family->partner_account_id).' المبلغ فعلاً.');
        $ack = PartnerSettlementAck::query()->firstOrCreate(
            ['partner_settlement_id' => $s->id, 'partner_family_id' => $family->id, 'kind' => 'receipt'],
            ['amount' => $mine['due'], 'signature' => $signature, 'signed_at' => now(), 'ip' => $ip],
        );
        if ($ack->wasRecentlyCreated) {
            $this->audit->log($s->partner_account_id, 'settlement.receipt_signed', $this->familyActor($family), 'partner_settlement', $s->id,
                null, ['amount' => (float) $mine['due']], null, $ip);
        }

        return $ack;
    }

    /** Before any payout, the partner can cancel a statement: its lines are open again, the record stays. */
    public function cancel(PartnerAccount $partner, int $id, string $reason, array $actor, ?string $ip): PartnerSettlement
    {
        abort_if(trim($reason) === '', 422, 'اكتب سبب إلغاء الكشف.');

        return DB::transaction(function () use ($partner, $id, $reason, $actor, $ip): PartnerSettlement {
            $s = $this->settlementFor($partner->id, $id, true);
            abort_unless(in_array($s->status, ['awaiting_families', 'disputed', 'families_approved', 'approved'], true), 409,
                'ما ينلغي كشف بدأ صرفه أو انلغى من قبل.');
            PartnerSaleItem::query()->where('partner_settlement_id', $s->id)->update(['partner_settlement_id' => null]);
            PartnerReturnItem::query()->where('partner_settlement_id', $s->id)->update(['partner_settlement_id' => null]);
            PartnerSettlementRequest::query()->where('partner_settlement_id', $s->id)->whereNull('number')->update(['status' => 'pending', 'partner_settlement_id' => null]);
            // A family's withdrawal request on this statement is closed as rejected: its reserved due is free again.
            PartnerSettlementRequest::query()->where('partner_settlement_id', $s->id)->whereNotNull('number')->whereIn('status', PartnerSettlementRequest::OPEN)
                ->update(['status' => 'rejected', 'reject_reason' => mb_substr(trim($reason), 0, 300), 'reviewed_by_name' => $actor['name'] ?? null, 'reviewed_at' => now()]);
            $before = ['status' => $s->status];
            $s->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => mb_substr(trim($reason), 0, 300)]);
            $this->audit->log($partner->id, 'settlement.cancelled', $actor, 'partner_settlement', $s->id, $before, ['status' => 'cancelled'], $reason, $ip);
            $this->notify->sendMany(collect($s->families)->pluck('family_id'), 'settlement_cancelled', "انلغى الكشف {$s->number}", $reason);

            return $s->fresh();
        });
    }

    /** One family's part of a settlement: statement, payout and receipt, for the portal and the receipt PDF. */
    public function familyView(PartnerSettlement $s, int $familyId, bool $withDocuments = false): array
    {
        $mine = collect($s->families)->firstWhere('family_id', $familyId) ?? [];
        $acks = PartnerSettlementAck::query()->where('partner_settlement_id', $s->id)->where('partner_family_id', $familyId)->get()->keyBy('kind');
        $payout = PartnerSettlementPayout::query()->where('partner_settlement_id', $s->id)->where('partner_family_id', $familyId)->first();
        $statement = $acks['statement'] ?? null;
        $receipt = $acks['receipt'] ?? null;
        $legacy = $payout === null && $s->status === 'legacy_unverified';

        return [
            'family_id' => $familyId, 'family' => $mine['family'] ?? null, 'due' => (float) ($mine['due'] ?? 0),
            'sales' => (float) ($mine['sales'] ?? 0), 'commission' => (float) ($mine['commission'] ?? 0), 'qty' => (int) ($mine['qty'] ?? 0),
            'returned' => (float) ($mine['returned'] ?? 0),
            'statement' => $statement ? ($statement->dispute_reason
                ? ['state' => 'disputed', 'reason' => $statement->dispute_reason, 'at' => $statement->signed_at?->toIso8601String()]
                : ['state' => 'approved', 'at' => $statement->signed_at?->toIso8601String()] + ($withDocuments ? ['signature' => $statement->signature] : []))
                : ['state' => 'pending'],
            'payout' => $payout ? [
                'method' => $payout->method, 'reference' => $payout->reference, 'amount' => (float) $payout->amount,
                'paid_at' => $payout->paid_at?->toIso8601String(), 'by' => $payout->executed_by_name,
                'has_proof' => $payout->proof !== null, 'proof_sha256' => $payout->proof_sha256,
            ] + ($withDocuments ? ['proof' => $payout->proof] : []) : ($legacy ? [
                // Recorded before the payout step existed: no method, reference or proof. Not counted as paid
                // until the family signs its receipt.
                'method' => 'legacy', 'verified' => $receipt !== null, 'reference' => null, 'amount' => (float) ($mine['due'] ?? 0),
                'paid_at' => $s->created_at?->toIso8601String(), 'by' => null, 'has_proof' => false, 'proof_sha256' => null,
            ] : null),
            'receipt' => $receipt ? ['signed_at' => $receipt->signed_at?->toIso8601String(), 'ip' => $withDocuments ? $receipt->ip : null]
                + ($withDocuments ? ['signature' => $receipt->signature] : []) : null,
        ];
    }

    public function payload(PartnerSettlement $s): array
    {
        return [
            'id' => $s->id, 'number' => $s->number, 'status' => $s->status,
            'from' => $s->period_from?->toDateString(), 'to' => $s->period_to?->toDateString(),
            'sales' => (float) $s->sales_total, 'commission' => (float) $s->commission_total, 'due' => (float) $s->family_total,
            'qty' => (int) $s->items_count, 'note' => $s->note, 'created_at' => $s->created_at?->toIso8601String(),
            'approved_by' => $s->approved_by_name, 'approved_at' => $s->approved_at?->toIso8601String(),
            'cancelled_at' => $s->cancelled_at?->toIso8601String(), 'cancel_reason' => $s->cancel_reason,
            'needs_pin' => (float) $s->family_total > self::verifyAbove(),
            'families' => collect($s->families)->map(fn ($f) => $this->familyView($s, (int) $f['family_id']))->values(),
            // Kept for older app builds: families that signed the receipt.
            'acks' => PartnerSettlementAck::query()->where('partner_settlement_id', $s->id)->where('kind', 'receipt')->get()
                ->map(fn ($a) => ['family_id' => $a->partner_family_id, 'signed_at' => $a->signed_at?->toIso8601String()])->values(),
        ];
    }
}
