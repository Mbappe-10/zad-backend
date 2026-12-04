<?php

namespace App\Services\Partners;

use App\Models\Order;
use App\Models\OrderCouponUsage;
use App\Models\PartnerAccount;
use App\Models\PartnerStoreCoupon;
use App\Models\PartnerStoreCouponUsage;

/**
 * A partner's store coupon on a real order. Hooks into the existing coupon endpoint (not the payment files):
 * the discount is priced here from the order's own lines, stored on the order like any coupon, and its
 * snapshot tells the settlement that the partner funds it (familySharePercent 100, ZAD Sync 0).
 * The use is reserved now, redeemed when the order is paid, released if it fails or is cancelled.
 */
class PartnerOrderCouponService
{
    public function __construct(
        private readonly PartnerStoreCouponService $coupons,
        private readonly PartnerSettings $settings,
    ) {}

    /** @return array{0: Order, 1: array, 2: float}|null null when the code is not this partner store's coupon */
    public function apply(Order $locked, string $code): ?array
    {
        $store = $locked->store;
        $partner = $store ? PartnerAccount::query()->where('productive_family_id', $store->productive_family_id)->first() : null;
        if ($partner === null) {
            return null;
        }
        $coupon = PartnerStoreCoupon::query()->where('store_id', $store->id)->where('code', mb_strtoupper(trim($code)))->first();
        if ($coupon === null) {
            return null;
        }
        abort_unless($this->settings->financeV2Enabled(), 422, 'كوبونات متجر الشريك غير مفعّلة بعد.');

        $this->releaseFor($locked, $coupon->id);
        $items = $locked->items()->get(['product_id', 'quantity'])
            ->map(fn ($i) => ['product_id' => (int) $i->product_id, 'quantity' => (int) $i->quantity])->all();
        $usage = $this->coupons->reserve($store, $code, $items, $this->customerKey($locked), $this->ref($locked));
        $discount = round($usage->discount_halalas / 100, 2);

        $locked->update([
            'discount' => $discount,
            'total' => round(max(0, (float) $locked->subtotal + (float) $locked->delivery_fee + (float) $locked->tax - $discount), 2),
            'payment_status' => Order::PAYMENT_UNPAID,
        ]);
        $snapshot = [
            'source' => 'partner_store', 'partnerStoreCouponId' => $coupon->id, 'partnerStoreCouponUsageId' => $usage->id,
            'discountScope' => 'products', 'zadSharePercent' => 0, 'familySharePercent' => 100, 'driverSharePercent' => 0,
            'basis' => 'products_subtotal_before_partner_discount',
        ];
        OrderCouponUsage::query()->updateOrCreate(['order_id' => $locked->id], [
            'customer_id' => $locked->customer_id, 'platform_record_id' => null, 'coupon_code' => $coupon->code,
            'discount_type' => $coupon->discount_type, 'discount_value' => (float) $coupon->discount_value,
            'max_discount' => $discount, 'minimum_order' => round($coupon->min_order_halalas / 100, 2),
            'subtotal_snapshot' => (float) $locked->subtotal, 'delivery_fee_snapshot' => (float) $locked->delivery_fee,
            'discount_amount' => $discount, 'status' => 'applied', 'coupon_snapshot' => $snapshot,
        ]);

        return [$locked->fresh(['items', 'store']), [
            'code' => $coupon->code, 'discount_scope' => 'products', 'zad_share_percent' => 0,
            'family_share_percent' => 100, 'driver_share_percent' => 0, 'partner_store' => true,
        ], $discount];
    }

    /** Removed coupon, or replaced by another: the held use goes back. */
    public function releaseFor(Order $order, ?int $exceptCouponId = null): void
    {
        foreach (PartnerStoreCouponUsage::query()->where('order_ref', $this->ref($order))->where('status', 'reserved')
            ->when($exceptCouponId, fn ($q) => $q->where('coupon_id', '!=', $exceptCouponId))->get() as $u) {
            $this->coupons->release($u);
        }
    }

    /** Called from the order observer. Paid → redeemed (once); failed / cancelled / refunded → released. */
    public function orderChanged(Order $order): void
    {
        $usages = PartnerStoreCouponUsage::query()->where('order_ref', $this->ref($order))->get();
        if ($usages->isEmpty()) {
            return;
        }
        $ended = in_array($order->status, [Order::STATUS_CANCELLED, Order::STATUS_REJECTED], true)
            || in_array($order->payment_status, [Order::PAYMENT_FAILED, Order::PAYMENT_REFUNDED], true);
        foreach ($usages as $u) {
            if ($ended) {
                $this->coupons->release($u);
            } elseif ($order->payment_status === Order::PAYMENT_PAID) {
                $this->coupons->redeem($u);
            }
        }
    }

    private function ref(Order $order): string
    {
        return 'order-'.$order->id;
    }

    private function customerKey(Order $order): string
    {
        return $order->customer_id ? 'customer:'.$order->customer_id : 'phone:'.($order->contact_phone ?: 'order-'.$order->id);
    }
}
