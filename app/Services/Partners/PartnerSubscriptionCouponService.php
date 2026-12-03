<?php

namespace App\Services\Partners;

use App\Models\FamilyStorePlan;
use App\Models\FamilyStorePurchase;
use App\Models\PartnerAccount;
use App\Models\PartnerSubscriptionCoupon;
use App\Models\PartnerSubscriptionCouponRedemption;
use App\Models\ProductiveFamily;
use App\Services\App\FamilySubscriptionCouponService;
use Illuminate\Validation\ValidationException;

/**
 * Coupons for the partner plan only. Same shape as the family subscription coupon service so the
 * purchase flow can use either one, but a separate table: a family code can never discount the
 * partner plan, and a partner code can never discount a family plan, Cashier Pro or an order.
 */
class PartnerSubscriptionCouponService
{
    public function __construct(private readonly PartnerAccountService $partners) {}

    /**
     * @return array{coupon: ?PartnerSubscriptionCoupon, original_halalas: int, discount_halalas: int, final_halalas: int}
     */
    public function quote(?string $code, FamilyStorePlan $plan, ProductiveFamily $family, int $originalHalalas, bool $lock = false): array
    {
        $none = ['coupon' => null, 'original_halalas' => $originalHalalas, 'discount_halalas' => 0, 'final_halalas' => $originalHalalas];
        abort_unless($plan->code === PartnerAccountService::PLAN_CODE, 422);
        $partner = $this->partners->forFamily($family);
        abort_unless($partner !== null, 403, 'الباقة خاصة بحسابات الشركاء.');
        $code = FamilySubscriptionCouponService::normalize($code);
        if ($code === '') {
            $code = $this->recurringCode($partner);
            if ($code === null) {
                return $none;
            }
        }

        $query = PartnerSubscriptionCoupon::query()->where('code', $code);
        $coupon = $lock ? $query->lockForUpdate()->first() : $query->first();
        $fail = fn (string $message) => throw ValidationException::withMessages(['coupon' => [$message]]);

        if (! $coupon || $coupon->status !== 'active') {
            $fail('كود الخصم غير صحيح أو متوقف.');
        }
        if ($coupon->starts_at && $coupon->starts_at->isFuture()) {
            $fail('كود الخصم لم يبدأ بعد.');
        }
        if ($coupon->ends_at && $coupon->ends_at->isPast()) {
            $fail('انتهت صلاحية كود الخصم.');
        }
        $cycles = array_map('intval', array_values(array_filter((array) ($coupon->duration_days ?? []))));
        if ($cycles !== [] && ! in_array((int) $plan->duration_days, $cycles, true)) {
            $fail('كود الخصم لا ينطبق على مدة هذا الاشتراك.');
        }
        $isNew = $this->partners->isNew($partner);
        if ($coupon->audience === 'new_only' && ! $isNew) {
            $fail('كود الخصم للشركاء الجدد فقط.');
        }
        if ($coupon->audience === 'selected' && ! in_array($partner->id, array_map('intval', (array) $coupon->partner_ids), true)) {
            $fail('كود الخصم غير مخصص لحسابك.');
        }
        if ($coupon->applies_to === 'first' && ! $isNew) {
            $fail('كود الخصم للاشتراك الأول فقط.');
        }
        if ($coupon->applies_to === 'renewal' && $isNew) {
            $fail('كود الخصم للتجديد فقط.');
        }
        $offer = (bool) data_get($plan->capabilities, 'offer_active', false);
        if ($offer && ! $coupon->combinable_with_offer) {
            $fail('كود الخصم لا يجتمع مع العرض الحالي.');
        }

        $used = PartnerSubscriptionCouponRedemption::query()->where('coupon_id', $coupon->id)->whereIn('status', ['reserved', 'redeemed']);
        if ($coupon->max_redemptions !== null && (clone $used)->count() >= $coupon->max_redemptions) {
            $fail('انتهى عدد مرات استخدام كود الخصم.');
        }
        // A recurring coupon keeps its discount on every renewal; otherwise the per-partner limit applies.
        $alreadyUsedByPartner = (clone $used)->where('partner_account_id', $partner->id)->count();
        if (! $coupon->recurring && $coupon->per_partner_limit > 0 && $alreadyUsedByPartner >= $coupon->per_partner_limit) {
            $fail('سبق لمنشأتك استخدام كود الخصم هذا.');
        }

        $value = max((float) $coupon->discount_value, 0);
        $discount = $coupon->discount_type === 'percentage'
            ? (int) round($originalHalalas * min($value, 100) / 100)
            : (int) round($value * 100);
        $discount = min($discount, $originalHalalas);
        $final = $originalHalalas - $discount;
        if ($final > 0 && $final < FamilySubscriptionCouponService::MIN_CHARGE_HALALAS) {
            $final = min(FamilySubscriptionCouponService::MIN_CHARGE_HALALAS, $originalHalalas);
            $discount = $originalHalalas - $final;
        }

        return ['coupon' => $coupon, 'original_halalas' => $originalHalalas, 'discount_halalas' => $discount, 'final_halalas' => $final];
    }

    /** The recurring coupon this partner redeemed before, while it is still usable. */
    private function recurringCode(PartnerAccount $partner): ?string
    {
        $couponId = PartnerSubscriptionCouponRedemption::query()->where('partner_account_id', $partner->id)
            ->where('status', 'redeemed')->latest('id')->value('coupon_id');
        $coupon = $couponId ? PartnerSubscriptionCoupon::query()->find($couponId) : null;

        return $coupon && $coupon->recurring && $coupon->status === 'active'
            && (! $coupon->ends_at || $coupon->ends_at->isFuture()) ? $coupon->code : null;
    }

    public function reserve(PartnerSubscriptionCoupon $coupon, FamilyStorePurchase $purchase, int $discountHalalas): void
    {
        $partner = PartnerAccount::query()->where('productive_family_id', $purchase->productive_family_id)->firstOrFail();
        PartnerSubscriptionCouponRedemption::query()->create([
            'coupon_id' => $coupon->id, 'purchase_id' => $purchase->id,
            'partner_account_id' => $partner->id, 'discount_halalas' => $discountHalalas, 'status' => 'reserved',
        ]);
    }

    /** Idempotent: a repeated payment confirmation finds the row already redeemed and does nothing. */
    public function redeem(FamilyStorePurchase $purchase): void
    {
        $redemption = PartnerSubscriptionCouponRedemption::query()->where('purchase_id', $purchase->id)->lockForUpdate()->first();
        if (! $redemption || $redemption->status === 'redeemed') {
            return;
        }
        $redemption->update(['status' => 'redeemed']);
        PartnerSubscriptionCoupon::query()->whereKey($redemption->coupon_id)->increment('redeemed_count');
        PartnerSubscriptionCoupon::query()->whereKey($redemption->coupon_id)->increment('discount_total_halalas', $redemption->discount_halalas);
    }

    /** A failed or replaced attempt gives the use back. */
    public function release(FamilyStorePurchase $purchase): void
    {
        PartnerSubscriptionCouponRedemption::query()->where('purchase_id', $purchase->id)
            ->where('status', 'reserved')->update(['status' => 'released']);
    }
}
