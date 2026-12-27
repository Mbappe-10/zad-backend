<?php

namespace App\Services\Market;

use App\Models\MarketerOrder;
use App\Models\MarketMessageSetting;
use App\Models\Order;
use App\Models\OrderCouponUsage;
use App\Services\Marketers\MarketerLedger;
use App\Services\OrderSettlementService;

/** The true result of a coupon, order by order, from paid orders that were not cancelled or refunded. Before tax. */
class CouponProfitService
{
    public function __construct(private readonly OrderSettlementService $settlements, private readonly MarketerLedger $marketers) {}

    public function report(string $code): array
    {
        $fee = MarketMessageSetting::current()->gateway_fee;
        $r = ['orders' => 0, 'losing_orders' => 0, 'sales' => 0.0, 'commission' => 0.0, 'gateway' => 0.0, 'discount' => 0.0, 'marketer' => 0.0, 'profit' => 0.0];

        OrderCouponUsage::query()->whereRaw('UPPER(coupon_code) = ?', [strtoupper(trim($code))])->whereIn('status', ['applied', 'consumed'])
            ->orderBy('id')->chunkById(300, function ($usages) use (&$r, $fee): void {
                $orders = Order::query()->with('store')->whereIn('id', $usages->pluck('order_id'))->where('payment_status', Order::PAYMENT_PAID)
                    ->whereNotIn('status', Order::cancelledStatuses())->get()->keyBy('id');
                $marketers = MarketerOrder::query()->whereIn('order_id', $orders->keys())->get()->keyBy('order_id');
                foreach ($usages as $usage) {
                    $order = $orders->get($usage->order_id);
                    if ($order === null) {
                        continue;
                    }
                    $commission = $this->settlements->expectedFamilyCommission($order);
                    // Only ZAD Sync's part of the discount is its cost; a family's or a courier's part is theirs.
                    $discount = (float) $usage->discount_amount * min(100, max(0, (float) ($usage->coupon_snapshot['zadSharePercent'] ?? 100))) / 100;
                    $row = $marketers->get($order->id);
                    $marketer = $row === null ? 0.0 : ($row->amount ?? $this->marketers->commission($row, $order));
                    $profit = $commission - $fee - $discount - $marketer;
                    $r['orders']++;
                    $r['losing_orders'] += $profit < -0.004 ? 1 : 0;
                    $r['sales'] += (float) $order->subtotal;
                    $r['commission'] += $commission;
                    $r['gateway'] += $fee;
                    $r['discount'] += $discount;
                    $r['marketer'] += $marketer;
                    $r['profit'] += $profit;
                }
            });

        return array_map(fn ($v) => is_float($v) ? round($v, 2) : $v, $r);
    }
}
