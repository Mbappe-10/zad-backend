<?php

namespace App\Services\Marketers;

use App\Models\Marketer;
use App\Models\MarketerOrder;
use App\Models\MarketerSetting;
use App\Models\Order;
use App\Services\OrderSettlementService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What a marketer earned. Every paid order with the coupon is counted and shown as it is: on its way,
 * delivered or cancelled. The commission is written once when the order arrives and never recalculated.
 */
class MarketerLedger
{
    public const ZONE = 'Asia/Riyadh';

    public function __construct(private readonly OrderSettlementService $settlements, private readonly MarketerNotifier $notifier) {}

    /** The marketer's part of what is left for ZAD Sync after the gateway and the customer's discount. */
    public function commission(MarketerOrder $row, Order $order): float
    {
        $left = $this->settlements->expectedFamilyCommission($order) - $row->gateway_fee - (float) $order->discount;

        return round(max(0, $left) * $row->share_percent / 100, 2);
    }

    /** What ZAD Sync keeps from the order after the marketer. */
    public function zadKeeps(MarketerOrder $row, Order $order, float $commission): float
    {
        return round($this->settlements->expectedFamilyCommission($order) - $row->gateway_fee - (float) $order->discount - $commission, 2);
    }

    /** Called when an order changes. Never throws: a commission never blocks an order. */
    public function handle(Order $order): void
    {
        try {
            $row = MarketerOrder::query()->with('marketer')->where('order_id', $order->id)->first();
            if ($row === null) {
                return;
            }
            $this->settle($row, $order);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function settle(MarketerOrder $row, Order $order): void
    {
        $state = $this->state($order);
        $marketer = $row->marketer;
        if ($state === 'pending') {
            $this->notifier->event($marketer, "new|{$order->id}", 'طلب جديد بكوبونك',
                'عمولتك '.self::money($this->commission($row, $order)).' ريال، وتثبت لما يوصل الطلب.');
        }
        if ($state === 'delivered' && $row->fixed_at === null) {
            $amount = $this->commission($row, $order);
            $at = $order->delivered_at ?? now();
            $wrote = MarketerOrder::query()->whereKey($row->id)->whereNull('fixed_at')
                ->update(['amount' => $amount, 'fixed_at' => $at, 'voided_at' => null, 'updated_at' => now()]);
            if ($wrote) {
                $this->rewards($marketer, CarbonImmutable::parse($at)->timezone(self::ZONE)->format('Y-m'));
                $this->notifier->event($marketer, "fixed|{$order->id}", 'وصل الطلب وثبتت عمولتك', 'انضاف لك '.self::money($amount).' ريال.');
            }
        } elseif ($row->fixed_at !== null && ($state === 'cancelled') !== ($row->voided_at !== null)) {
            $row->update(['voided_at' => $state === 'cancelled' ? now() : null]);
            $this->rewards($marketer, $row->fixed_at->timezone(self::ZONE)->format('Y-m'));
        }
    }

    /** null: never paid, so it is not a use of the coupon. */
    public function state(?Order $order): ?string
    {
        if ($order === null) {
            return null;
        }
        if ($order->payment_status === Order::PAYMENT_REFUNDED || ($order->isCancelled() && $order->isPaid())) {
            return 'cancelled';
        }
        if (! $order->isPaid()) {
            return null;
        }

        return $order->isCompleted() ? 'delivered' : 'pending';
    }

    /**
     * @return Collection<int, array{id: int, number: string, date: string, sales: float, discount: float, by: string, state: string, amount: float, zad: float, at: ?string}>
     */
    public function lines(Marketer $marketer): Collection
    {
        return MarketerOrder::query()->with(['order.store', 'marketer'])->where('marketer_id', $marketer->id)->orderByDesc('id')->get()
            ->map(function (MarketerOrder $row): ?array {
                $state = $this->state($row->order);
                if ($state === null) {
                    return null;
                }
                // Catches an order that changed while the server was asleep.
                if (($state === 'delivered' && $row->fixed_at === null) || ($row->fixed_at !== null && ($state === 'cancelled') !== ($row->voided_at !== null))) {
                    $this->settle($row, $row->order);
                    $row->refresh();
                }
                $amount = $state === 'cancelled' ? 0.0 : ($row->amount ?? $this->commission($row, $row->order));

                return ['id' => $row->id, 'number' => (string) $row->order->number,
                    'date' => $row->order->created_at->timezone(self::ZONE)->toDateString(), 'sales' => (float) $row->order->subtotal,
                    'discount' => (float) $row->order->discount, 'by' => $row->discount_by, 'state' => $state, 'amount' => round($amount, 2),
                    'zad' => $state === 'cancelled' ? 0.0 : $this->zadKeeps($row, $row->order, $amount),
                    'at' => $row->fixed_at?->timezone(self::ZONE)->toDateTimeString()];
            })->filter()->values();
    }

    public function summary(Marketer $marketer, ?Collection $lines = null): array
    {
        $lines ??= $this->lines($marketer);
        $live = $lines->where('state', '!=', 'cancelled');
        $delivered = $lines->where('state', 'delivered');
        $rewards = (float) DB::table('marketer_rewards')->where('marketer_id', $marketer->id)->whereNull('voided_at')->sum('amount');
        $paid = (float) DB::table('marketer_payouts')->where('marketer_id', $marketer->id)->sum('amount');
        $fixed = (float) $delivered->sum('amount');
        $month = now(self::ZONE)->format('Y-m');
        $thisMonth = $delivered->filter(fn (array $l): bool => str_starts_with((string) $l['at'], $month))->count();

        return ['uses' => $lines->count(), 'pending_orders' => $lines->where('state', 'pending')->count(), 'delivered_orders' => $delivered->count(),
            'cancelled_orders' => $lines->where('state', 'cancelled')->count(), 'sales' => round((float) $live->sum('sales'), 2),
            'discounts' => round((float) $live->sum('discount'), 2), 'commission' => round($fixed, 2),
            'pending' => round((float) $lines->where('state', 'pending')->sum('amount'), 2), 'rewards' => round($rewards, 2), 'paid_out' => round($paid, 2),
            'balance' => round($fixed + $rewards - $paid, 2), 'zad_profit' => round((float) $live->sum('zad') - $rewards, 2), 'month_delivered' => $thisMonth];
    }

    /** Goals reached this month are written once; one that is no longer true after a refund is marked, not deleted. */
    private function rewards(Marketer $marketer, string $month): void
    {
        $from = CarbonImmutable::createFromFormat('Y-m-d H:i:s', $month.'-01 00:00:00', self::ZONE);
        $count = MarketerOrder::query()->where('marketer_id', $marketer->id)->whereNull('voided_at')
            ->where('fixed_at', '>=', $from->utc())->where('fixed_at', '<', $from->addMonth()->utc())->count();
        foreach (MarketerSetting::current()->goals as $goal) {
            if ($count >= (int) $goal['orders']) {
                $new = DB::table('marketer_rewards')->insertOrIgnore(['marketer_id' => $marketer->id, 'month' => $month, 'goal' => (int) $goal['orders'],
                    'amount' => (float) $goal['amount'], 'created_at' => now(), 'updated_at' => now()]);
                if ($new) {
                    $this->notifier->event($marketer, "goal|{$month}|{$goal['orders']}", 'مبروك، وصلت هدف الشهر',
                        $goal['orders'].' طلبات وصلت. مكافأتك '.self::money((float) $goal['amount']).' ريال انضافت لرصيدك.');
                }
            }
        }
        $rows = DB::table('marketer_rewards')->where('marketer_id', $marketer->id)->where('month', $month);
        (clone $rows)->where('goal', '>', $count)->whereNull('voided_at')->update(['voided_at' => now()]);
        (clone $rows)->where('goal', '<=', $count)->whereNotNull('voided_at')->update(['voided_at' => null]);
    }

    /** This week's order of everyone by delivered orders, nicknames only. The week starts on Sunday. */
    public function rank(Marketer $me): array
    {
        $from = CarbonImmutable::now(self::ZONE)->startOfDay();
        $from = $from->subDays($from->dayOfWeek)->utc();
        $counts = MarketerOrder::query()->whereNull('voided_at')->where('fixed_at', '>=', $from)->groupBy('marketer_id')
            ->selectRaw('marketer_id, COUNT(*) as orders')->pluck('orders', 'marketer_id');
        $rows = Marketer::query()->where('status', 'active')->where(fn ($q) => $q->whereIn('id', $counts->keys())->orWhere('id', $me->id))
            ->get(['id', 'nickname'])->map(fn (Marketer $m): array => ['nickname' => $m->nickname, 'orders' => (int) ($counts[$m->id] ?? 0), 'me' => $m->id === $me->id])
            ->sortByDesc('orders')->values();
        // Equal numbers share a place.
        $rows = $rows->map(fn (array $r): array => ['place' => $rows->where('orders', '>', $r['orders'])->count() + 1, ...$r]);

        return ['top' => $rows->take(10)->values(), 'me' => $rows->firstWhere('me', true)];
    }

    public function streak(Marketer $marketer): array
    {
        $days = DB::table('marketer_shares')->where('marketer_id', $marketer->id)->orderByDesc('day')->limit(400)->pluck('day')
            ->map(fn ($d): string => substr((string) $d, 0, 10))->flip();
        $day = CarbonImmutable::now(self::ZONE)->startOfDay();
        $today = isset($days[$day->toDateString()]);
        $day = $today ? $day : $day->subDay();
        $count = 0;
        while (isset($days[$day->toDateString()])) {
            $count++;
            $day = $day->subDay();
        }

        return ['days' => $count, 'today' => $today];
    }

    public static function money(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
