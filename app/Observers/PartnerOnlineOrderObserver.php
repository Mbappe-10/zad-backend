<?php

namespace App\Observers;

use App\Models\Order;
use App\Services\Partners\PartnerOnlineOrderService;
use Illuminate\Support\Facades\Schema;

/** Order changed: paid → per-family invoices; cancelled / failed → release or credit notes. Never throws. */
class PartnerOnlineOrderObserver
{
    public function updated(Order $order): void
    {
        if (PartnerOnlineItemObserver::ready() && ($order->wasChanged('payment_status') || $order->wasChanged('status'))) {
            app(PartnerOnlineOrderService::class)->orderChanged($order);
            try {
                app(\App\Services\Partners\PartnerOrderCouponService::class)->orderChanged($order);
            } catch (\Throwable $e) {
                report($e); // a coupon counter never blocks an order update
            }
        }
    }
}
