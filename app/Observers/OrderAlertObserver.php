<?php

namespace App\Observers;

use App\Models\Order;
use App\Services\Notifications\OrderAlertService;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;

/** Paid, ready or assigned: the right phone rings at once. orders:alerts sends the reminders. */
class OrderAlertObserver implements ShouldHandleEventsAfterCommit
{
    public function updated(Order $order): void
    {
        if ($order->wasChanged(['payment_status', 'status', 'driver_id'])) {
            app(OrderAlertService::class)->handle($order->fresh(['store', 'schedule']) ?? $order);
        }
    }
}
