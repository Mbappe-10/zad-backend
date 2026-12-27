<?php

namespace App\Services\App;

use App\Models\Order;
use App\Models\OrderSchedule;
use App\Models\PartnerAccount;
use App\Models\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Leaves a family enough time between two orders: with a 60 minute gap and an order due at 6:00,
 * the next customer can choose 7:00 or later (or 5:00 or earlier). 0 minutes = off.
 */
class FamilyScheduleSlots
{
    /** An unpaid order holds its time while the customer is on the payment page, no longer. */
    private const UNPAID_HOLD_MINUTES = 10;

    public function __construct(private readonly PlatformOperationGate $gate) {}

    /** Partner stores run their own kitchen and system: no gap there. */
    public function gapMinutes(Store $store): int
    {
        $gap = (int) min(720, max(0, $this->gate->number('orders_sales', 'scheduleGapMinutes', 0)));
        if ($gap === 0 || ($store->productive_family_id !== null
            && PartnerAccount::query()->where('productive_family_id', $store->productive_family_id)->exists())) {
            return 0;
        }

        return $gap;
    }

    /** @return Collection<int, Carbon> times already taken at this store, oldest first */
    public function busyTimes(Store $store, int $gap, ?string $guestSessionId = null): Collection
    {
        if ($gap === 0) {
            return collect();
        }

        return OrderSchedule::query()
            ->join('orders', 'orders.id', '=', 'order_schedules.order_id')
            ->where('orders.store_id', $store->id)
            ->whereIn('orders.status', Order::runningStatuses())
            ->where('order_schedules.family_status', '!=', 'declined')
            ->where('order_schedules.delivery_at', '>', now()->subMinutes($gap)->utc())
            ->where(fn ($q) => $q
                ->where('orders.payment_status', Order::PAYMENT_PAID)
                ->orWhereExists(fn ($f) => $f->select(DB::raw(1))->from('sponsored_order_fundings')
                    ->whereColumn('sponsored_order_fundings.order_id', 'orders.id')->where('sponsored_order_fundings.status', 'committed'))
                ->orWhere(fn ($u) => $u
                    ->where('orders.payment_status', Order::PAYMENT_UNPAID)
                    ->where('orders.created_at', '>', now()->subMinutes(self::UNPAID_HOLD_MINUTES))
                    // A customer retrying the same basket never blocks themselves.
                    ->when($guestSessionId, fn ($g) => $g->where('orders.guest_session_id', '!=', $guestSessionId))))
            ->whereNotExists(fn ($d) => $d->select(DB::raw(1))->from('order_preparation_decisions')
                ->whereColumn('order_preparation_decisions.order_id', 'orders.id')->where('order_preparation_decisions.status', 'refund_review'))
            ->orderBy('order_schedules.delivery_at')
            ->select('order_schedules.*')
            ->get()
            ->map(fn (OrderSchedule $schedule): Carbon => Carbon::parse($schedule->delivery_at)->utc())
            ->values();
    }

    /** The wanted time when it is free, otherwise the first free time after it. */
    public function firstFree(Carbon $wanted, Collection $busy, int $gap): Carbon
    {
        $free = $wanted->copy();
        foreach ($busy as $taken) {
            if (abs($free->getTimestamp() - $taken->getTimestamp()) < $gap * 60) {
                $free = $taken->copy()->addMinutes($gap);
            }
        }

        return $free;
    }

    public static function label(Carbon $time): string
    {
        $local = $time->copy()->timezone('Asia/Riyadh');
        $clock = $local->format('g:i').($local->format('A') === 'AM' ? ' صباحًا' : ' مساءً');

        return $local->isSameDay(now('Asia/Riyadh')) ? "الساعة {$clock}" : $local->format('Y/m/d')." الساعة {$clock}";
    }
}
