<?php

namespace App\Services\App;

use App\Models\FamilyCashierGrant;
use App\Models\FamilyStorePurchase;
use App\Models\ProductiveFamily;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * A Cashier Pro subscription the customer paid the owner directly (bank transfer or cash), outside Moyasar.
 * The invoice carries the amount really received and says how it was paid; it never mentions Moyasar.
 */
class ManualCashierInvoiceService
{
    public const MODE = 'manual';

    public const METHODS = ['transfer' => 'تحويل بنكي', 'cash' => 'نقداً'];

    public function __construct(
        private readonly CashierZadService $cashier,
        private readonly FamilySubscriptionReceiptService $receipts,
    ) {}

    /**
     * With $grantId the time was given before: the invoice covers that period and adds no days.
     * Without it, $days of Pro time are added now. $requestId makes a repeated click return the same invoice.
     */
    public function issue(int $familyId, int $amountHalalas, string $method, string $requestId, int $by, ?int $days = null, ?int $grantId = null, ?string $paidOn = null): FamilyStorePurchase
    {
        // The day the money arrived (Makkah time). The invoice itself is always issued today.
        $paidAt = $paidOn === null || $paidOn === now('Asia/Riyadh')->toDateString()
            ? now() : Carbon::parse($paidOn, 'Asia/Riyadh')->setTime(12, 0)->utc();
        $purchase = DB::transaction(function () use ($familyId, $amountHalalas, $method, $requestId, $by, $days, $grantId, $paidAt): FamilyStorePurchase {
            ProductiveFamily::query()->whereKey($familyId)->lockForUpdate()->firstOrFail();
            $existing = FamilyStorePurchase::query()->where('given_id', $requestId)->first();
            if ($existing) {
                abort_unless($existing->mode === self::MODE && $existing->productive_family_id === $familyId, 409, 'رقم الطلب مستخدم من قبل.');

                return $existing;
            }
            $grant = null;
            if ($grantId !== null) {
                $grant = FamilyCashierGrant::query()->whereKey($grantId)->where('productive_family_id', $familyId)->lockForUpdate()->first();
                abort_unless($grant, 404, 'المنحة غير موجودة لهذا المحل.');
                abort_if($grant->revoked_at !== null, 422, 'المنحة مسحوبة، ما تنفع لها فاتورة.');
                abort_if($grant->purchase_id !== null, 422, 'هذي المدة لها فاتورة من قبل.');
                abort_unless($grant->source === 'owner_grant', 422, 'الفاتورة للمدة اللي منحتها أنت فقط.');
                $days = max(1, (int) round($grant->starts_at->diffInSeconds($grant->ends_at, true) / 86400));
            }
            abort_if($days === null, 422, 'حدد المدة.');

            $purchase = FamilyStorePurchase::query()->create([
                'productive_family_id' => $familyId,
                'created_by' => $by,
                'plan_code' => CashierZadService::PLAN_CODE,
                'amount_halalas' => $amountHalalas,
                'original_amount_halalas' => $amountHalalas,
                'discount_halalas' => 0,
                'duration_days' => $days,
                'currency' => 'SAR',
                'mode' => self::MODE,
                'status' => 'paid',
                'paid_at' => $paidAt,
                'given_id' => $requestId,
                'callback_token_hash' => hash('sha256', Str::random(64)),
                'expires_at' => now(),
            ]);
            if ($grant) {
                // The same period, now paid for: dates stay as they are.
                $grant->update(['purchase_id' => $purchase->id, 'source' => 'purchase']);
            } else {
                $this->cashier->addTime($familyId, $days * 86400, 'purchase', 'دفع مباشر: '.self::METHODS[$method], $purchase->id, $by);
            }
            $this->receipts->issue($purchase->fresh(), 'MANUAL-'.$purchase->id, [
                'intro' => 'تم سداد اشتراك الكاشير مباشرة ('.self::METHODS[$method].').',
                'footer' => 'صدرت هذه الفاتورة بعد استلام المبلغ مباشرة من العميل.',
                'payment_method' => $method,
                'moyasar_payment_id' => null,
            ]);
            Log::info('manual cashier invoice', ['purchase_id' => $purchase->id, 'family_id' => $familyId,
                'amount_halalas' => $amountHalalas, 'method' => $method, 'grant_id' => $grantId, 'by' => $by]);

            return $purchase;
        }, 3);
        // The invoice is already recorded; a failed archive is retried when it is downloaded.
        rescue(fn () => $this->receipts->pdf($purchase->fresh()));

        return $purchase->fresh();
    }
}
