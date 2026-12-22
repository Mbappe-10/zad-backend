<?php

namespace App\Services\App;

use App\Models\CashierMaterial;
use App\Models\CashierOptionRecipeItem;
use App\Models\CashierProduction;
use App\Models\CashierRecipeItem;
use App\Models\Product;
use App\Models\SaleReceipt;
use App\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Cashier Zad stock. One product catalog for the online store and the cashier;
 * tracked products lose stock on every paid sale (online or direct) and gain it
 * from production runs, which also use up raw materials and packaging.
 */
class CashierInventoryService
{
    public function ready(): bool
    {
        return Product::hasCashierColumns() && Schema::hasTable('cashier_stock_moves');
    }

    /**
     * Is stock live for this store? Only with Cashier Pro. Without it quantities are
     * kept but frozen: nothing is blocked or taken, and products are just on/off.
     */
    public function active(?Store $store): bool
    {
        if (! $store || ! $this->ready()) {
            return false;
        }
        return (bool) (app(CashierZadService::class)->entitlement($store->productiveFamily)['features']['inventory'] ?? false);
    }

    /** Stock change for a tracked product; never below zero. Returns the new balance or null when not tracked. */
    public function moveProduct(int $productId, int $change, string $reason, ?string $reference = null): ?int
    {
        return DB::transaction(function () use ($productId, $change, $reason, $reference): ?int {
            $product = Product::query()->whereKey($productId)->lockForUpdate()->first();
            if (! $product || ! $product->track_stock) {
                return null;
            }
            $balance = max(0, (int) $product->stock_quantity + $change);
            $product->forceFill(['stock_quantity' => $balance])->save();
            DB::table('cashier_stock_moves')->insert([
                'store_id' => $product->store_id, 'product_id' => $product->id, 'change' => $change,
                'balance' => $balance, 'reason' => $reason, 'reference' => $reference,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return $balance;
        });
    }

    public function moveMaterial(CashierMaterial $material, float $change, string $reason, ?string $reference = null): float
    {
        $balance = round(max(0, $material->quantity + $change), 6);
        $material->forceFill(['quantity' => $balance])->save();
        DB::table('cashier_stock_moves')->insert([
            'store_id' => $material->store_id, 'material_id' => $material->id, 'change' => round($change, 6),
            'balance' => $balance, 'reason' => $reason, 'reference' => $reference,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $balance;
    }

    /** Every paid sale takes its items out of stock, once per receipt. */
    public function applySale(SaleReceipt $receipt): void
    {
        if (! $this->ready() || ! $this->active(Store::query()->find($receipt->store_id))) {
            return;
        }
        try {
            $reason = $receipt->sale_type === SaleReceipt::TYPE_PLATFORM ? 'sale_online' : 'sale_quick';
            if (DB::table('cashier_stock_moves')->where('reference', $receipt->number)->where('reason', $reason)->exists()) {
                return;
            }
            foreach ((array) $receipt->items as $item) {
                if (! empty($item['product_id'])) {
                    $this->moveProduct((int) $item['product_id'], -abs((int) ($item['quantity'] ?? 0)), $reason, $receipt->number);
                }
            }
            $this->useIngredients($receipt, $reason);
            app(CashierSupplyService::class)->onSale($receipt);
        } catch (\Throwable $e) {
            Log::warning('cashier stock not updated for receipt', ['receipt' => $receipt->id, 'error' => $e->getMessage()]);
        }
    }

    /** Products made when ordered use up their recipe (or the chosen option's) with every sale. */
    private function useIngredients(SaleReceipt $receipt, string $reason): void
    {
        $sold = collect((array) $receipt->items)->filter(fn ($i) => ! empty($i['product_id']));
        $made = DB::table('cashier_product_pricing')->where('store_id', $receipt->store_id)->where('made_to_order', true)
            ->whereIn('product_id', $sold->pluck('product_id')->unique())->pluck('product_id')->map(fn ($id) => (int) $id)->all();
        $sold = $sold->filter(fn ($i) => in_array((int) $i['product_id'], $made, true));
        if ($sold->isEmpty()) {
            return;
        }
        $amounts = [];
        foreach ($sold as $i) {
            foreach ($this->recipeOf((int) $i['product_id'], isset($i['option_id']) ? (int) $i['option_id'] : null) as $line) {
                $amounts[$line->material_id] = ($amounts[$line->material_id] ?? 0) + $line->per_unit * abs((int) ($i['quantity'] ?? 0));
            }
        }
        DB::transaction(function () use ($amounts, $receipt, $reason): void {
            // Always in the same order, so two sales at once never wait on each other in a circle.
            foreach (CashierMaterial::query()->where('store_id', $receipt->store_id)->whereIn('id', array_keys($amounts))->orderBy('id')->lockForUpdate()->get() as $m) {
                $this->moveMaterial($m, -$amounts[$m->id], $reason, $receipt->number);
            }
        });
        app(CashierSupplyService::class)->afterMaterialsUsed(Store::query()->findOrFail($receipt->store_id));
    }

    /** @return \Illuminate\Support\Collection<int, CashierRecipeItem> */
    private function recipeOf(int $productId, ?int $optionId): \Illuminate\Support\Collection
    {
        return $optionId
            ? CashierOptionRecipeItem::query()->where('option_id', $optionId)->get()
            : CashierRecipeItem::query()->where('product_id', $productId)->get();
    }

    /** Production run: product stock up, materials down by the recipe. */
    public function produce(Store $store, Product $product, int $quantity, ?int $by, ?int $planned = null, ?\App\Models\CashierStaff $staff = null, ?int $optionId = null): CashierProduction
    {
        abort_unless($product->store_id === $store->id, 404);

        return DB::transaction(function () use ($store, $product, $quantity, $by, $planned, $staff, $optionId): CashierProduction {
            // The materials are spent on what was meant to come out; what is missing is waste.
            $expected = max($quantity, (int) $planned);
            $items = $this->recipeOf($product->id, $optionId);
            $materials = CashierMaterial::query()->whereIn('id', $items->pluck('material_id'))->where('store_id', $store->id)
                ->lockForUpdate()->get()->keyBy('id');
            $used = [];
            $total = 0.0;
            foreach ($items as $item) {
                $material = $materials->get($item->material_id);
                if (! $material) {
                    continue;
                }
                $amount = round($item->per_unit * $expected, 6);
                $cost = round($amount * $material->unit_cost, 2);
                $total += $cost;
                $short = $material->quantity < $amount;
                $this->moveMaterial($material, -$amount, 'production', 'product:'.$product->id);
                $used[] = ['material_id' => $material->id, 'name' => $material->name, 'unit' => $material->unit,
                    'amount' => $amount, 'cost' => $cost, 'short' => $short];
            }
            if (! $product->track_stock) {
                $product->forceFill(['track_stock' => true, 'stock_quantity' => 0])->save();
            }
            if ($quantity > 0) {
                $this->moveProduct($product->id, $quantity, 'production', 'product:'.$product->id);
            }
            $waste = $expected - $quantity;
            $extra = [];
            $wasteService = app(CashierWasteService::class);
            if ($wasteService->ready()) {
                $extra = [
                    'planned_quantity' => $expected, 'waste_quantity' => $waste,
                    'waste_cost' => $expected > 0 ? round($total / $expected * $waste, 2) : 0,
                    'over_tolerance' => $waste > 0 && $waste / $expected * 100 > $wasteService->tolerance($store) + 0.0001,
                    'staff_id' => $staff?->id, 'staff_name' => $staff?->name,
                ];
            }

            return CashierProduction::query()->create([
                'store_id' => $store->id, 'product_id' => $product->id, 'quantity' => $quantity,
                'unit_cost' => $expected > 0 ? round($total / $expected, 3) : 0, 'total_cost' => round($total, 2),
                'materials' => $used, 'created_by' => $by,
            ] + $extra);
        });
    }

    /** Everything the inventory screens and reports need. */
    public function snapshot(Store $store): array
    {
        $products = Product::query()->where('store_id', $store->id)->whereNull('deleted_at')
            ->orderBy('name_ar')->get(['id', 'store_id', 'name_ar', 'price', 'images', 'status', 'is_available', 'cashier_only', 'track_stock', 'stock_quantity', 'compare_at_price']);
        $recipes = CashierRecipeItem::query()->whereIn('product_id', $products->pluck('id'))->with('material')->get()->groupBy('product_id');
        $materials = CashierMaterial::query()->where('store_id', $store->id)->orderBy('kind')->orderBy('name')->get();

        $pricing = app(CashierPricingService::class);
        $settings = $pricing->settings($store->id);
        $options = $pricing->options($store->id);
        $screens = app(CashierScreenService::class);

        return [
            'products' => $products->map(function (Product $p) use ($recipes, $settings, $options, $screens): array {
                $recipe = $recipes->get($p->id, collect());
                $cost = round(CashierPricingService::cost($recipe), 2);
                $row = $settings->get($p->id);
                $extra = (float) ($row->shop_extra_cost ?? 0);
                $shop = CashierPricingService::shopPrice($p, $row);

                return [
                    'id' => $p->id,
                    'name' => $p->name_ar,
                    'price' => (float) $p->price,
                    'image' => is_array($p->images) ? ($p->images[0] ?? null) : null,
                    // Same full link the cashier uses: a stored path alone does not open in the browser.
                    'image_url' => $screens->productPayload($p)['image_url'] ?? null,
                    'cashier_only' => (bool) $p->cashier_only,
                    'track_stock' => (bool) $p->track_stock,
                    'stock' => $p->track_stock ? (int) $p->stock_quantity : null,
                    'unit_cost' => $recipe->isEmpty() ? null : $cost,
                    'profit' => $recipe->isEmpty() ? null : round($shop - $cost - $extra, 2),
                    'recipe' => CashierPricingService::recipePayload($recipe),
                    'shop_price' => $row?->shop_price === null ? null : (float) $row->shop_price,
                    'shop_extra_cost' => $extra,
                    'online_extra_cost' => (float) ($row->online_extra_cost ?? 0),
                    'made_to_order' => (bool) ($row->made_to_order ?? false),
                    'options' => $options->get($p->id, collect())->map(function ($o) use ($extra): array {
                        $c = round(CashierPricingService::cost($o->recipe), 2);

                        return ['id' => $o->id, 'name' => $o->name, 'price' => $o->price, 'unit_cost' => $o->recipe->isEmpty() ? null : $c,
                            'profit' => $o->recipe->isEmpty() ? null : round($o->price - $c - $extra, 2),
                            'recipe' => CashierPricingService::recipePayload($o->recipe)];
                    })->values()->all(),
                ];
            })->values()->all(),
            'materials' => $materials->map(fn (CashierMaterial $m) => [
                'id' => $m->id, 'name' => $m->name, 'kind' => $m->kind, 'unit' => $m->unit,
                'quantity' => $m->quantity, 'unit_cost' => $m->unit_cost, 'low_alert' => $m->low_alert,
                'pack_size' => $m->pack_size ?: null, 'use_unit' => $m->use_unit,
                'value' => round($m->quantity * $m->unit_cost, 2),
                'low' => $m->low_alert !== null && $m->quantity <= $m->low_alert,
                'supplier_id' => $m->supplier_id ?? null,
                'reorder_quantity' => isset($m->reorder_quantity) ? (float) $m->reorder_quantity : null,
            ])->values()->all(),
        ];
    }
}
