<?php

namespace App\Observers;

use App\Models\Order;
use App\Services\App\CashierCourierService;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;

/** A courier ride asked for from a cashier was cancelled (by the shop or by Zad Sync): the shop's wallet gets it back. */
class CourierOrderObserver implements ShouldHandleEventsAfterCommit
{
    public function updated(Order $order): void
    {
        if ($order->kind === CashierCourierService::KIND && $order->wasChanged('status') && $order->isCancelled()) {
            app(CashierCourierService::class)->orderCancelled($order);
        }
    }
}
