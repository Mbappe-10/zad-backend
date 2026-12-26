<?php

namespace App\Services\Market;

use App\Models\FamilyStorePlan;
use App\Models\MarketMessageSetting;
use App\Models\MarketOffer;
use App\Models\Order;
use App\Models\OrderCouponUsage;
use App\Models\PartnerAccount;
use App\Services\OrderSettlementService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Automatic offers on family orders: one per order, the one that saves the customer most.
 * ZAD Sync pays for it (zadSharePercent 100), so the family's and the courier's dues never move,
 * and it can never cost more than ZAD Sync's commission on that order after the gateway fee.
 * It is stored like any coupon, so payment, receipts and settlement already understand it.
 */
class MarketOfferService
{
    private const PREFIX = 'OFFER-';

    /** An order that was started but not paid keeps its place in a limited offer for this long. */
    private const HOLD_MINUTES = 60;

    public function __construct(private readonly OrderSettlementService $settlements) {}

    /** @return Collection<int, MarketOffer> offers that are on today and still have uses left */
    public function live(): Collection
    {
        if (! MarketMessageSetting::current()->enabled) {
            return collect();
        }
        $today = now('Asia/Riyadh');

        return MarketOffer::query()->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('starts_on')->orWhereDate('starts_on', '<=', $today->toDateString()))
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today->toDateString()))
            ->orderBy('sort_order')->orderBy('id')->get()
            ->filter(fn (MarketOffer $o) => ! is_array($o->days) || $o->days === [] || in_array($today->dayOfWeek, $o->days, true))
            ->filter(fn (MarketOffer $o) => $o->max_orders === null || $this->taken($o) < $o->max_orders)
            ->values();
    }

    /** What the customer app needs. No costs or profits here. */
    public function forCustomers(): array
    {
        $s = MarketMessageSetting::current();
        $offers = $this->live();

        return [
            'enabled' => $s->enabled && $offers->isNotEmpty(),
            'first_seconds' => $s->first_seconds, 'page_seconds' => $s->page_seconds,
            'stay_seconds' => $s->stay_seconds, 'every_seconds' => $s->every_seconds,
            'pages' => $s->pages ?? MarketMessageSetting::PAGES,
            'offers' => $offers->map(fn (MarketOffer $o) => [
                'id' => $o->id, 'kind' => $o->kind, 'title' => $o->title, 'subtitle' => $o->subtitle, 'details' => $o->details,
                'min_subtotal' => $o->min_subtotal, 'min_items' => $o->min_items, 'percent' => $o->percent, 'max_cost' => $o->max_cost,
                'first_order_only' => $o->first_order_only, 'ends_on' => $o->ends_on?->toDateString(),
                'remaining' => $o->max_orders === null ? null : max(0, $o->max_orders - $this->taken($o)),
            ])->all(),
        ];
    }

    /** Puts the best offer on an unpaid order that has no discount yet. Returns the amount saved. */
    public function applyTo(Order $order): float
    {
        return DB::transaction(function () use ($order): float {
            $locked = Order::query()->lockForUpdate()->find($order->id);
            if ($locked === null || ! $this->canCarryOffer($locked)) {
                return 0.0;
            }
            $best = null;
            $amount = 0.0;
            $room = max(0, round($this->settlements->expectedFamilyCommission($locked) - MarketMessageSetting::current()->gateway_fee, 2));
            foreach ($this->live() as $offer) {
                $saves = min($this->saving($offer, $locked), $room);
                if ($saves > $amount) {
                    [$best, $amount] = [$offer, round($saves, 2)];
                }
            }
            if ($best === null || $amount <= 0) {
                return 0.0;
            }
            if ($best->max_orders !== null) {
                // Two customers racing for the last use: the second one waits here, then sees it gone.
                MarketOffer::query()->whereKey($best->id)->lockForUpdate()->first();
                if ($this->taken($best, $locked->id) >= $best->max_orders) {
                    return 0.0;
                }
            }
            $this->setDiscount($locked, $amount);
            OrderCouponUsage::query()->updateOrCreate(['order_id' => $locked->id], [
                'customer_id' => $locked->customer_id, 'platform_record_id' => null, 'coupon_code' => $best->code(),
                'discount_type' => $best->kind, 'discount_value' => $best->percent ?? $best->max_cost, 'max_discount' => $best->max_cost,
                'minimum_order' => $best->min_subtotal, 'subtotal_snapshot' => (float) $locked->subtotal,
                'delivery_fee_snapshot' => (float) $locked->delivery_fee, 'discount_amount' => $amount, 'status' => 'applied',
                'coupon_snapshot' => ['source' => 'market_offer', 'offerId' => $best->id, 'nameAr' => $best->title,
                    'discountScope' => in_array($best->kind, ['delivery', 'half_delivery'], true) ? 'delivery' : 'subtotal',
                    'zadSharePercent' => 100, 'familySharePercent' => 0, 'driverSharePercent' => 0],
            ]);
            $order->setRawAttributes($locked->getAttributes(), true);

            return $amount;
        });
    }

    /** The offer now on an unpaid order, if any. */
    public function on(Order $order): ?OrderCouponUsage
    {
        return OrderCouponUsage::query()->where('order_id', $order->id)->where('status', 'applied')
            ->where('coupon_code', 'like', self::PREFIX.'%')->first();
    }

    /** Takes the offer off (the caller holds the order's lock) so another discount can take its place. */
    public function clear(Order $locked): void
    {
        $usage = $this->on($locked);
        if ($usage !== null && ! $locked->isPaid()) {
            $usage->update(['status' => 'removed']);
            $this->setDiscount($locked, 0);
        }
    }

    /** Paid orders, plus those being paid right now. */
    public function taken(MarketOffer $offer, ?int $exceptOrderId = null): int
    {
        return DB::table('order_coupon_usages as u')->join('orders as o', 'o.id', '=', 'u.order_id')
            ->where('u.coupon_code', $offer->code())->whereIn('u.status', ['applied', 'consumed'])
            ->whereNotIn('o.status', [Order::STATUS_CANCELLED, Order::STATUS_REJECTED])
            ->when($exceptOrderId, fn ($q) => $q->where('o.id', '<>', $exceptOrderId))
            ->where(fn ($q) => $q->where('o.payment_status', Order::PAYMENT_PAID)
                ->orWhere('o.created_at', '>=', now()->subMinutes(self::HOLD_MINUTES)))
            ->count();
    }

    /** Paid uses only: how many, what they sold and what they cost ZAD Sync. */
    public function results(MarketOffer $offer): array
    {
        $row = DB::table('order_coupon_usages as u')->join('orders as o', 'o.id', '=', 'u.order_id')
            ->where('u.coupon_code', $offer->code())->where('u.status', 'consumed')->where('o.payment_status', Order::PAYMENT_PAID)
            ->whereNotIn('o.status', [Order::STATUS_CANCELLED, Order::STATUS_REJECTED])
            ->selectRaw('COUNT(*) as uses, COALESCE(SUM(u.discount_amount), 0) as cost, COALESCE(SUM(o.subtotal), 0) as sales')->first();

        return ['uses' => (int) $row->uses, 'cost' => round((float) $row->cost, 2), 'sales' => round((float) $row->sales, 2)];
    }

    /** ZAD Sync's lowest commission rate on a direct family's store: offers must be safe even there. */
    public function lowestCommissionPercent(): float
    {
        $gate = app(\App\Services\App\PlatformOperationGate::class);
        if (! $gate->enabled('finance', 'commissionsEnabled', true)) {
            return 0.0;
        }
        $rates = FamilyStorePlan::query()->pluck('commission_percent')->filter(fn ($v) => $v !== null)->map(fn ($v) => (float) $v);

        return $rates->isNotEmpty() ? (float) $rates->min() : $this->settlements->defaultFamilyCommissionPercent();
    }

    /** ZAD Sync's profit on the smallest order that qualifies, with the offer at its dearest. Before tax. */
    public function lowestProfit(string $kind, float $min, float $maxCost, ?float $percent = null, ?float $commission = null): float
    {
        $cost = match ($kind) {
            'message' => 0.0,
            'percent' => $maxCost > 0 ? min($min * (float) $percent / 100, $maxCost) : $min * (float) $percent / 100,
            default => $maxCost,
        };

        return round($min * ($commission ?? $this->lowestCommissionPercent()) / 100 - MarketMessageSetting::current()->gateway_fee - $cost, 2);
    }

    private function canCarryOffer(Order $order): bool
    {
        if ($order->isPaid() || $order->isCancelled() || $order->isSponsoredFunded() || (float) $order->discount > 0) {
            return false;
        }
        if (DB::table('zad_payment_attempts')->where('order_id', $order->id)->exists()) {
            return false;
        }
        $familyId = $order->store?->productive_family_id;

        return $familyId !== null && ! PartnerAccount::query()->where('productive_family_id', $familyId)->exists();
    }

    private function saving(MarketOffer $offer, Order $order): float
    {
        $subtotal = (float) $order->subtotal;
        if ($offer->kind === 'message' || $subtotal < $offer->min_subtotal) {
            return 0.0;
        }
        $items = $order->items()->get(['quantity', 'unit_price']);
        if ($offer->min_items > 0 && (int) $items->sum('quantity') < $offer->min_items) {
            return 0.0;
        }
        if ($offer->first_order_only && $this->hasOrderedBefore($order)) {
            return 0.0;
        }
        $delivery = max(0, (float) $order->delivery_fee);
        $value = match ($offer->kind) {
            'delivery' => $delivery,
            'half_delivery' => $delivery / 2,
            'cheapest' => (float) $items->min('unit_price'),
            'percent' => $subtotal * (float) $offer->percent / 100,
            'fixed' => $offer->max_cost,
            default => 0.0,
        };

        return round(max(0, $offer->max_cost > 0 ? min($value, $offer->max_cost) : $value), 2);
    }

    private function hasOrderedBefore(Order $order): bool
    {
        $phone = trim((string) $order->contact_phone);

        return Order::query()->where('id', '<>', $order->id)->where('payment_status', Order::PAYMENT_PAID)
            ->where(function ($q) use ($order, $phone): void {
                $q->where('guest_session_id', $order->guest_session_id ?: '-');
                if ($phone !== '') {
                    $q->orWhere('contact_phone', $phone);
                }
                if ($order->customer_id !== null) {
                    $q->orWhere('customer_id', $order->customer_id);
                }
            })->exists();
    }

    private function setDiscount(Order $locked, float $discount): void
    {
        $locked->update(['discount' => $discount, 'total' => round(max(0, (float) $locked->subtotal
            + (float) $locked->delivery_fee + (float) $locked->tax - $discount), 2)]);
    }
}
