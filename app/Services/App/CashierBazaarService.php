<?php

namespace App\Services\App;

use App\Models\CashierBazaar;
use App\Models\SaleReceipt;
use App\Models\Store;
use App\Services\SaleReceiptService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** «وضع المعارض»: one fair at a time; its sales and its costs together give what it really brought. */
class CashierBazaarService
{
    public const COSTS = ['rent' => 'إيجار الطاولة', 'transport' => 'نقل', 'supplies' => 'مستلزمات', 'salaries' => 'أجرة مساعدين', 'marketing' => 'طباعة ودعاية', 'other' => 'أخرى'];

    private static ?bool $ready = null;

    public function __construct(private readonly CashierZadService $cashier, private readonly FeatureRollout $rollout) {}

    public function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('cashier_bazaars') && Schema::hasColumn('sale_receipts', 'bazaar_id') && Schema::hasColumn('cashier_expenses', 'bazaar_id');
    }

    public function open(Store $store): bool
    {
        return $this->ready() && $this->rollout->on('bazaar_mode', $store)
            && (bool) ($this->cashier->entitlement($store->productiveFamily)['features']['bazaar_mode'] ?? false);
    }

    /** A fair that started is finished and read even after the feature is closed. */
    public function usable(Store $store): bool
    {
        return $this->ready() && ($this->open($store) || CashierBazaar::query()->where('store_id', $store->id)->exists());
    }

    public function current(Store $store): ?CashierBazaar
    {
        return $this->ready() ? CashierBazaar::query()->where('store_id', $store->id)->whereNull('closed_at')->latest('id')->first() : null;
    }

    public function start(Store $store, string $name): CashierBazaar
    {
        return DB::transaction(function () use ($store, $name): CashierBazaar {
            Store::query()->whereKey($store->id)->lockForUpdate()->first();
            abort_if($this->current($store) !== null, 422, 'عندك معرض مفتوح. أقفله أول.');

            return CashierBazaar::query()->create(['store_id' => $store->id, 'name' => trim($name), 'opened_at' => now()]);
        });
    }

    public function brief(CashierBazaar $bazaar): array
    {
        return ['id' => $bazaar->id, 'name' => $bazaar->name, 'opened_at' => $bazaar->opened_at?->toISOString(), 'closed_at' => $bazaar->closed_at?->toISOString()];
    }

    public function report(CashierBazaar $bazaar): array
    {
        $receipts = SaleReceipt::query()->where('store_id', $bazaar->store_id)->where('bazaar_id', $bazaar->id)->get();
        $kept = fn (SaleReceipt $r): float => max(0, (float) $r->total - (float) ($r->returned_total ?? 0));
        // The tax in the price is the state's, not hers.
        $vat = round((float) $receipts->sum(fn (SaleReceipt $r): float => (float) $r->total > 0 ? $kept($r) * (float) ($r->vat_amount ?? 0) / (float) $r->total : 0), 2);
        $sales = round((float) $receipts->sum($kept), 2);

        $lines = $receipts->flatMap(fn (SaleReceipt $r): array => (array) $r->items);
        $goods = $this->goods($bazaar->store_id, $lines->all());
        $expenses = DB::table('cashier_expenses')->where('store_id', $bazaar->store_id)->where('bazaar_id', $bazaar->id)->orderBy('id')->get();
        $costs = round((float) $expenses->sum('amount'), 2);

        return $this->brief($bazaar) + [
            'sales_count' => $receipts->count(),
            'sales_total' => $sales,
            'returned' => round((float) $receipts->sum(fn (SaleReceipt $r): float => (float) ($r->returned_total ?? 0)), 2),
            'vat' => $vat,
            'methods' => $receipts->groupBy('payment_method')->map(fn ($g, $m): array => [
                'method' => $m, 'label' => SaleReceiptService::METHOD_LABELS[$m] ?? $m, 'count' => $g->count(), 'total' => round((float) $g->sum($kept), 2)])->values(),
            'top' => $lines->groupBy('name')->map(fn ($g, $n): array => ['name' => (string) $n, 'quantity' => (int) $g->sum('quantity'), 'total' => round((float) $g->sum('total'), 2)])
                ->sortByDesc('total')->take(5)->values(),
            'costs' => $expenses->map(fn ($e): array => ['id' => (int) $e->id, 'label' => self::COSTS[$e->category] ?? $e->category, 'note' => $e->note, 'amount' => (float) $e->amount])->values(),
            'costs_total' => $costs,
            'goods_cost' => $goods['cost'],
            // Sold products whose cost she has not entered: the net is before their cost.
            'goods_unknown' => $goods['unknown'],
            'net' => round($sales - $vat - $costs - $goods['cost'], 2),
        ];
    }

    /** @return array{cost: float, unknown: list<string>} */
    private function goods(int $storeId, array $lines): array
    {
        $snapshot = collect(app(CashierInventoryService::class)->snapshot(Store::query()->findOrFail($storeId))['products'])->keyBy('id');
        $cost = 0.0;
        $unknown = [];
        foreach ($lines as $line) {
            $product = isset($line['product_id']) ? $snapshot->get($line['product_id']) : null;
            $unit = isset($line['option_id']) && $product
                ? (collect($product['options'])->firstWhere('id', $line['option_id'])['unit_cost'] ?? null)
                : ($product['unit_cost'] ?? null);
            if ($unit === null) {
                $unknown[] = (string) ($line['name'] ?? '');

                continue;
            }
            $cost += (float) $unit * (int) ($line['quantity'] ?? 0);
        }

        return ['cost' => round($cost, 2), 'unknown' => array_values(array_unique($unknown))];
    }
}
