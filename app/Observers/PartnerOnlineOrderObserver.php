<?php

namespace App\Observers;

use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Partners\PartnerOnlineOrderService;
use Illuminate\Support\Facades\Schema;

/** Hooks a partner's families' products into the existing order flow. See PartnerOnlineOrderService. */
class PartnerOnlineOrderObserver
{
    private static ?bool $ready = null;

    private static function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('partner_online_reservations');
    }

    /** OrderItem created: reserve (may refuse the order, inside its transaction, before any payment). */
    public function created(OrderItem $item): void
    {
        if (self::ready()) {
            app(PartnerOnlineOrderService::class)->reserve($item);
        }
    }

    /** Order updated: paid, cancelled, failed. Never throws. */
    public function updated(Order $order): void
    {
        if (self::ready() && ($order->wasChanged('payment_status') || $order->wasChanged('status'))) {
            app(PartnerOnlineOrderService::class)->orderChanged($order);
        }
    }
}
