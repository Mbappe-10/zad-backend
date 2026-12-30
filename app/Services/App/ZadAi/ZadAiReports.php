<?php

namespace App\Services\App\ZadAi;

use App\Models\Product;
use App\Models\SaleReceipt;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every number Zad AI says comes from here, and every query here is filtered by ONE store id
 * handed in by the caller from the signed-in cashier context (never from the question).
 * Read-only: nothing in this class writes.
 */
final class ZadAiReports
{
    public function __construct(private readonly int $storeId) {}

    /** Paid receipts of the store in the period (all channels). */
    private function receipts(Carbon $from, Carbon $to, array $cols = ['*']): Collection
    {
        return SaleReceipt::query()->where('store_id', $this->storeId)->where('status', 'paid')
            ->whereBetween('issued_at', [$from->copy()->utc(), $to->copy()->utc()])->get($cols);
    }

    public function summary(Carbon $from, Carbon $to): array
    {
        $r = $this->receipts($from, $to, ['total', 'subtotal', 'discount', 'line_discount', 'payment_method', 'sale_type', 'issued_at', 'vat_amount']);
        $total = round((float) $r->sum('total'), 2);
        $count = $r->count();
        $hours = $r->groupBy(fn ($x) => Carbon::parse($x->issued_at)->setTimezone(ZadAiLanguage::TZ)->hour)->map->count()->sortDesc();
        $returns = $this->returnsTotal($from, $to);

        return [
            'total' => $total,
            'count' => $count,
            'average' => $count ? round($total / $count, 2) : 0.0,
            'cash' => round((float) $r->where('payment_method', 'cash')->sum('total'), 2),
            'network' => round((float) $r->whereIn('payment_method', ['network', 'card', 'mada'])->sum('total'), 2),
            'other' => round((float) $r->whereNotIn('payment_method', ['cash', 'network', 'card', 'mada', 'credit'])->sum('total'), 2),
            'credit' => round((float) $r->where('payment_method', 'credit')->sum('total'), 2),
            'online' => round((float) $r->where('sale_type', SaleReceipt::TYPE_PLATFORM)->sum('total'), 2),
            'discounts' => round((float) $r->sum(fn ($x) => $x->discountGiven()), 2),
            'vat' => round((float) $r->sum('vat_amount'), 2),
            'returns' => $returns['total'],
            'returns_count' => $returns['count'],
            'net' => round($total - $returns['total'], 2),
            'peak_hour' => $hours->isNotEmpty() ? (int) $hours->keys()->first() : null,
            'peak_hour_count' => $hours->isNotEmpty() ? (int) $hours->first() : 0,
        ];
    }

    /** @return array<int, array{product_id:?int,name:string,quantity:int,revenue:float}> sorted by quantity */
    public function productLines(Carbon $from, Carbon $to): array
    {
        $rows = [];
        foreach ($this->receipts($from, $to, ['items']) as $r) {
            foreach ((array) $r->items as $i) {
                $pid = isset($i['product_id']) && $i['product_id'] ? (int) $i['product_id'] : null;
                $key = $pid ? 'p'.$pid : 'n'.($i['name'] ?? '');
                $qty = (int) ($i['quantity'] ?? 0);
                $rows[$key] ??= ['product_id' => $pid, 'name' => \App\Services\App\CashierPricingService::productName($i), 'quantity' => 0, 'revenue' => 0.0, 'options' => []];
                if (! empty($i['option_id'])) {
                    $rows[$key]['options'][(int) $i['option_id']] = ($rows[$key]['options'][(int) $i['option_id']] ?? 0) + $qty;
                }
                $rows[$key]['quantity'] += $qty;
                $rows[$key]['revenue'] += (float) ($i['total'] ?? ((float) ($i['unit_price'] ?? 0) * $qty));
            }
        }
        $rows = array_values($rows);
        usort($rows, fn ($a, $b) => [$b['quantity'], $b['revenue']] <=> [$a['quantity'], $a['revenue']]);

        return array_map(fn ($x) => ['revenue' => round($x['revenue'], 2)] + $x, $rows);
    }

    /** Active products of the store with no sale in the period, oldest-last-sale first. */
    public function unsold(Carbon $from, Carbon $to): array
    {
        $sold = array_filter(array_column($this->productLines($from, $to), 'product_id'));
        $products = Product::query()->where('store_id', $this->storeId)->whereNull('deleted_at')->where('status', 'active')
            ->whereNotIn('id', $sold ?: [0])->orderBy('name_ar')->limit(40)->get(['id', 'name_ar', 'price', 'created_at']);
        $last = $this->lastSold($products->pluck('id')->all());

        return $products->map(fn ($p) => [
            'product_id' => (int) $p->id,
            'name' => (string) $p->name_ar,
            'price' => (float) $p->price,
            'last_sold' => $last[$p->id] ?? null,
            'days_since' => isset($last[$p->id]) ? (int) Carbon::parse($last[$p->id])->diffInDays(now()) : null,
            'new' => $p->created_at && $p->created_at->greaterThan(now()->subDays(7)),
        ])->sortByDesc(fn ($x) => $x['days_since'] ?? 9999)->values()->all();
    }

    /** Last sale time per product over the last 120 days (one pass over the receipts). */
    public function lastSold(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }
        $want = array_flip($productIds);
        $out = [];
        SaleReceipt::query()->where('store_id', $this->storeId)->where('status', 'paid')
            ->where('issued_at', '>=', now()->subDays(120))->orderByDesc('issued_at')
            ->select(['id', 'items', 'issued_at'])->chunk(500, function ($chunk) use (&$out, $want): void {
                foreach ($chunk as $r) {
                    foreach ((array) $r->items as $i) {
                        $pid = (int) ($i['product_id'] ?? 0);
                        if ($pid && isset($want[$pid]) && ! isset($out[$pid])) {
                            $out[$pid] = Carbon::parse($r->issued_at)->toIso8601String();
                        }
                    }
                }
            });

        return $out;
    }

    public function staff(Carbon $from, Carbon $to): array
    {
        $rows = SaleReceipt::query()->where('store_id', $this->storeId)->where('status', 'paid')
            ->where('sale_type', '!=', SaleReceipt::TYPE_PLATFORM)
            ->whereBetween('issued_at', [$from->copy()->utc(), $to->copy()->utc()])
            ->get(['cashier_staff_id', 'staff_name', 'total', 'discount', 'line_discount']);
        $diffs = [];
        if (Schema::hasTable('cashier_shifts')) {
            foreach (DB::table('cashier_shifts')->where('store_id', $this->storeId)
                ->whereBetween('opened_at', [$from->copy()->utc(), $to->copy()->utc()])->get(['staff_id', 'summary']) as $s) {
                $sum = json_decode((string) $s->summary, true) ?: [];
                $diffs[(int) $s->staff_id] = ($diffs[(int) $s->staff_id] ?? 0) + (float) ($sum['difference'] ?? 0);
            }
        }

        return $rows->groupBy(fn ($r) => (int) $r->cashier_staff_id)->map(fn ($g, $id) => [
            'name' => $g->first()->staff_name ?: 'المالك',
            'count' => $g->count(),
            'total' => round((float) $g->sum('total'), 2),
            'discounts' => round((float) $g->sum(fn ($x) => $x->discountGiven()), 2),
            'cash_difference' => round((float) ($diffs[(int) $id] ?? 0), 2),
        ])->sortByDesc('total')->values()->all();
    }

    /** Photographed bills (purchase | expense) recorded in the period, newest first. */
    public function bills(string $kind, Carbon $from, Carbon $to): array
    {
        if (! Schema::hasTable('cashier_bills')) {
            return ['items' => [], 'total' => 0.0, 'vat' => 0.0, 'count' => 0, 'pending' => 0, 'no_qr' => 0, 'gallery' => 0, 'by' => []];
        }
        $rows = DB::table('cashier_bills')->where('store_id', $this->storeId)->where('kind', $kind)
            ->whereBetween('invoice_at', [$from->copy()->utc(), $to->copy()->utc()])
            ->where('status', '!=', 'rejected')->orderByDesc('invoice_at')->orderByDesc('id')->get();
        $cats = \App\Services\App\CashierBillService::PURCHASE_CATEGORIES + \App\Services\App\CashierBillService::EXPENSE_CATEGORIES;

        return [
            'items' => $rows->take(30)->map(fn ($b) => [
                'id' => (int) $b->id,
                'supplier' => $b->supplier_name ?: '—',
                'category' => $cats[$b->category] ?? $b->category,
                'total' => (float) $b->total,
                'vat' => (float) $b->vat_amount,
                'by' => $b->created_by_name ?: 'المالك',
                'at' => Carbon::parse($b->invoice_at, 'UTC')->setTimezone(ZadAiLanguage::TZ)->format('j/n H:i'),
                'status' => $b->status,
                'photo' => (bool) $b->photo_path,
                'qr_read' => (bool) $b->qr_read,
                'via' => $b->captured_via,
            ])->values()->all(),
            'total' => round((float) $rows->sum('total'), 2),
            'vat' => round((float) $rows->sum('vat_amount'), 2),
            'count' => $rows->count(),
            'pending' => $rows->where('status', 'pending')->count(),
            'no_qr' => $rows->where('qr_read', false)->count(),
            'gallery' => $rows->where('captured_via', 'gallery')->count(),
            'by' => $rows->groupBy(fn ($b) => $b->created_by_name ?: 'المالك')->map(fn ($g) => round((float) $g->sum('total'), 2))->sortDesc()->all(),
        ];
    }

    /** Supplier purchase orders received in the period (the «التوريد» screen). */
    public function supplyReceived(Carbon $from, Carbon $to): array
    {
        if (! Schema::hasTable('cashier_purchases')) {
            return ['count' => 0, 'total' => 0.0];
        }
        $q = DB::table('cashier_purchases')->where('store_id', $this->storeId)->where('status', 'received')
            ->whereBetween('received_at', [$from->copy()->utc(), $to->copy()->utc()]);

        return ['count' => (clone $q)->count(), 'total' => round((float) (clone $q)->sum('total'), 2)];
    }

    public function stock(): array
    {
        $products = Product::query()->where('store_id', $this->storeId)->whereNull('deleted_at')->where('status', 'active')
            ->where('track_stock', true)->where('stock_quantity', '<=', 5)->orderBy('stock_quantity')->limit(30)
            ->get(['id', 'name_ar', 'stock_quantity'])
            ->map(fn ($p) => ['name' => (string) $p->name_ar, 'quantity' => (int) $p->stock_quantity, 'unit' => 'حبة'])->all();
        $materials = [];
        if (Schema::hasTable('cashier_materials')) {
            $materials = DB::table('cashier_materials')->where('store_id', $this->storeId)
                ->whereNotNull('low_alert')->whereColumn('quantity', '<=', 'low_alert')->orderBy('quantity')->limit(30)
                ->get(['name', 'quantity', 'unit'])
                ->map(fn ($m) => ['name' => (string) $m->name, 'quantity' => (float) $m->quantity, 'unit' => (string) $m->unit])->all();
        }
        $tracked = Product::query()->where('store_id', $this->storeId)->whereNull('deleted_at')->where('status', 'active')->where('track_stock', true)->count();

        return ['products' => $products, 'materials' => $materials, 'tracked' => $tracked];
    }

    /** @return array{total:float,count:int,items:array} */
    public function returns(Carbon $from, Carbon $to): array
    {
        if (! Schema::hasTable('sale_returns')) {
            return ['total' => 0.0, 'count' => 0, 'items' => []];
        }
        $rows = DB::table('sale_returns')->where('store_id', $this->storeId)
            ->whereBetween('issued_at', [$from->copy()->utc(), $to->copy()->utc()])->orderByDesc('issued_at')->get(['total', 'reason', 'staff_name', 'issued_at']);

        return [
            'total' => round((float) $rows->sum('total'), 2),
            'count' => $rows->count(),
            'items' => $rows->take(20)->map(fn ($r) => ['total' => (float) $r->total, 'reason' => (string) $r->reason,
                'by' => $r->staff_name ?: 'المالك', 'at' => Carbon::parse($r->issued_at, 'UTC')->setTimezone(ZadAiLanguage::TZ)->format('j/n H:i')])->all(),
        ];
    }

    private function returnsTotal(Carbon $from, Carbon $to): array
    {
        $r = $this->returns($from, $to);

        return ['total' => $r['total'], 'count' => $r['count']];
    }

    /** Active products of the store, for spotting a product named in the question. */
    public function products(): Collection
    {
        return Product::query()->where('store_id', $this->storeId)->whereNull('deleted_at')
            ->get(['id', 'name_ar', 'price', 'category_id', 'images', 'status', 'track_stock', 'stock_quantity', 'created_at']);
    }

    /** Units sold per product id in a period. */
    public function soldMap(Carbon $from, Carbon $to): array
    {
        $out = [];
        foreach ($this->productLines($from, $to) as $l) {
            if ($l['product_id']) {
                $out[$l['product_id']] = $l['quantity'];
            }
        }

        return $out;
    }

    /** Share of the store's receipts that fall in each Riyadh hour range (0..1). */
    public function hourShare(Carbon $from, Carbon $to, int $startHour, int $endHour): float
    {
        $r = $this->receipts($from, $to, ['issued_at']);
        if ($r->isEmpty()) {
            return 0.0;
        }
        $in = $r->filter(function ($x) use ($startHour, $endHour) {
            $h = Carbon::parse($x->issued_at)->setTimezone(ZadAiLanguage::TZ)->hour;
            $h2 = $h < 5 ? $h + 24 : $h;

            return $h2 >= $startHour && $h2 < $endHour;
        })->count();

        return $in / $r->count();
    }
}
