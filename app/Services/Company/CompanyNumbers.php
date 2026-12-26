<?php

namespace App\Services\Company;

use App\Models\Order;
use App\Services\App\ZadAi\ZadAiLanguage;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read-only numbers of the market itself. It never opens a standalone cashier's or a partner cashier's own
 * sales: only orders placed on ZAD Sync. A paid order counts once, cancelled and refunded are apart.
 */
class CompanyNumbers
{
    public const LATE_MINUTES = 10;

    /** @param array{from: Carbon, to: Carbon} $p */
    private function orders(array $p): Builder
    {
        return DB::table('orders as o')->leftJoin('stores as s', 's.id', '=', 'o.store_id')->whereNull('o.deleted_at')
            ->whereBetween('o.created_at', [$p['from']->copy()->utc(), $p['to']->copy()->utc()]);
    }

    private function good(array $p): Builder
    {
        return $this->orders($p)->where('o.payment_status', Order::PAYMENT_PAID)->whereNotIn('o.status', Order::cancelledStatuses());
    }

    public function sales(array $p): array
    {
        $row = $this->good($p)->selectRaw('COUNT(*) as n, COALESCE(SUM(o.total), 0) as total, COALESCE(SUM(o.subtotal), 0) as products, COALESCE(SUM(o.delivery_fee), 0) as delivery, COALESCE(SUM(o.discount), 0) as discount')->first();

        return ['orders' => (int) $row->n, 'total' => (float) $row->total, 'products' => (float) $row->products, 'delivery' => (float) $row->delivery, 'discount' => (float) $row->discount];
    }

    /** Paid orders and what became of them; unpaid carts are not orders. */
    public function cancelled(array $p): array
    {
        $paid = $this->orders($p)->whereIn('o.payment_status', [Order::PAYMENT_PAID, Order::PAYMENT_REFUNDED]);
        $rows = (clone $paid)->where(fn ($q) => $q->whereIn('o.status', Order::cancelledStatuses())->orWhere('o.payment_status', Order::PAYMENT_REFUNDED))
            ->orderByDesc('o.id')->limit(30)->get(['o.number', 'o.total', 'o.payment_status', 's.name_ar as store']);
        $all = (clone $paid)->count();
        $count = (clone $paid)->where(fn ($q) => $q->whereIn('o.status', Order::cancelledStatuses())->orWhere('o.payment_status', Order::PAYMENT_REFUNDED))->count();

        return ['all' => $all, 'cancelled' => $count, 'percent' => $all > 0 ? round($count / $all * 100, 1) : 0.0, 'rows' => $rows];
    }

    /** Paid, and the family has not answered. A booking she already confirmed waits for its day, so it is left out. */
    public function waiting(): Collection
    {
        return DB::table('orders as o')->leftJoin('stores as s', 's.id', '=', 'o.store_id')->whereNull('o.deleted_at')
            ->where('o.status', Order::STATUS_PENDING)->where('o.payment_status', Order::PAYMENT_PAID)
            ->where('o.created_at', '<=', now()->subMinutes(self::LATE_MINUTES))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('order_schedules as c')->whereColumn('c.order_id', 'o.id')->where('c.family_status', '<>', 'pending'))
            ->orderBy('o.created_at')->limit(50)->get(['o.id', 'o.number', 'o.total', 'o.created_at', 's.name_ar as store']);
    }

    public function withoutDriver(): Collection
    {
        return DB::table('orders as o')->leftJoin('stores as s', 's.id', '=', 'o.store_id')->whereNull('o.deleted_at')
            ->where('o.status', Order::STATUS_READY)->whereNull('o.driver_id')
            ->orderBy('o.ready_at')->limit(50)->get(['o.id', 'o.number', 'o.total', 'o.ready_at', 'o.updated_at', 's.name_ar as store']);
    }

    /** Orders that reached the payment page and were never paid. */
    public function unfinishedPayments(array $p): array
    {
        $row = $this->orders($p)->whereIn('o.payment_status', [Order::PAYMENT_UNPAID, Order::PAYMENT_PENDING, Order::PAYMENT_FAILED])
            ->where('o.created_at', '<=', now()->subMinutes(30))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('zad_payment_attempts as a')->whereColumn('a.order_id', 'o.id'))
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(o.total), 0) as total')->first();

        return ['orders' => (int) $row->n, 'total' => (float) $row->total];
    }

    public function topProducts(array $p, int $limit = 5): Collection
    {
        return $this->good($p)->join('order_items as i', 'i.order_id', '=', 'o.id')->groupBy('i.product_name')
            ->selectRaw('i.product_name as name, SUM(i.quantity) as pieces, COUNT(DISTINCT o.id) as orders')->orderByDesc('pieces')->limit($limit)->get();
    }

    public function topStores(array $p, int $limit = 5): Collection
    {
        return $this->good($p)->groupBy('s.id', 's.name_ar')->selectRaw('s.name_ar as name, COUNT(*) as orders, SUM(o.subtotal) as total')
            ->orderByDesc('orders')->limit($limit)->get();
    }

    public function drivers(array $p): Collection
    {
        return $this->good($p)->join('drivers as d', 'd.id', '=', 'o.driver_id')->groupBy('d.id', 'd.name')
            ->selectRaw('d.name as name, COUNT(*) as orders')->orderByDesc('orders')->limit(10)->get();
    }

    /** Codes and automatic offers that were really paid with. */
    public function coupons(array $p): Collection
    {
        return $this->good($p)->join('order_coupon_usages as u', 'u.order_id', '=', 'o.id')->whereIn('u.status', ['applied', 'consumed'])
            ->groupBy('u.coupon_code')->selectRaw('u.coupon_code as code, COUNT(*) as uses, SUM(u.discount_amount) as cost, SUM(o.subtotal) as sales')
            ->orderByDesc('uses')->limit(10)->get();
    }

    /** Coupons that end within three days, from the coupons page. */
    public function endingCoupons(): Collection
    {
        $today = now(ZadAiLanguage::TZ)->startOfDay();

        return DB::table('platform_records')->where('resource', 'coupons-offers')->where('status', 'active')->whereNull('deleted_at')->get(['payload'])
            ->map(fn ($r) => (array) json_decode((string) $r->payload, true))
            ->filter(function (array $c) use ($today): bool {
                $end = (string) ($c['endDate'] ?? '');

                return preg_match('/^\d{4}-\d{2}-\d{2}/', $end) === 1
                    && Carbon::parse(substr($end, 0, 10), ZadAiLanguage::TZ)->betweenIncluded($today, $today->copy()->addDays(3));
            })->map(fn (array $c): array => ['code' => (string) ($c['code'] ?? ''), 'ends' => substr((string) $c['endDate'], 0, 10)])->values();
    }

    public function openTickets(): array
    {
        $rows = DB::table('platform_records')->where('resource', 'support')->where('status', 'open')->whereNull('deleted_at');

        return ['open' => (clone $rows)->count(), 'old' => (clone $rows)->where('updated_at', '<=', now()->subDay())->count()];
    }

    public function pendingPayouts(): array
    {
        $row = DB::table('payouts')->where('status', 'pending')->selectRaw('COUNT(*) as n, COALESCE(SUM(amount), 0) as total')->first();

        return ['count' => (int) $row->n, 'total' => (float) $row->total];
    }
}
