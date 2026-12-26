<?php

namespace App\Observers;

use App\Models\Order;
use App\Services\Marketers\MarketerLedger;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;

/** Paid, delivered, cancelled or refunded: the marketer's commission follows the order. */
class MarketerOrderObserver implements ShouldHandleEventsAfterCommit
{
    public function updated(Order $order): void
    {
        if ($order->wasChanged(['payment_status', 'status'])) {
            app(MarketerLedger::class)->handle($order->fresh(['store']) ?? $order);
        }
    }
}
