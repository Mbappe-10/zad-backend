<?php

namespace App\Services\App;

use App\Models\CashierMaterial;
use App\Models\CashierOptionRecipeItem;
use App\Models\CashierProductOption;
use App\Models\CashierRecipeItem;
use App\Models\Product;
use App\Models\SaleReceipt;
use App\Models\Store;
use App\Services\App\ZadAi\ZadAiSettings;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The cashier's product sheet: counter price, options, recipe in grams / ml / pieces and the profit
 * of one piece. The online store keeps its own price and never reads anything from here.
 */
class CashierPricingService
{
    public const USE_UNITS = ['جم', 'مل', 'حبة'];

    /** @return Collection<int, object> product id => its row */
    public function settings(int $storeId): Collection
    {
        return DB::table('cashier_product_pricing')->where('store_id', $storeId)->get()->keyBy('product_id');
    }

    /** @return Collection<int, Collection<int, CashierProductOption>> product id => active options with recipes */
    public function options(int $storeId): Collection
    {
        return CashierProductOption::query()->where('store_id', $storeId)->where('active', true)
            ->with('recipe.material')->orderBy('sort')->orderBy('id')->get()->groupBy('product_id');
    }

    public static function shopPrice(Product $p, ?object $row): float
    {
        return $row?->shop_price !== null ? (float) $row->shop_price : (float) $p->price;
    }

    /** The price before discount to show beside the counter price, or null when there is none. */
    public static function basePrice(Product $p, ?object $row): ?float
    {
        // A counter price of its own has nothing to do with the online «before» price.
        $before = $row?->shop_price === null && $p->compare_at_price !== null ? (float) $p->compare_at_price : 0.0;

        return $before > self::shopPrice($p, $row) ? $before : null;
    }

    /** Unit price after a percentage, in whole halalas (the app does the same sum). */
    public static function discounted(float $price, float $percent): float
    {
        $halalas = (int) round($price * 100);
        $keep = 10000 - (int) round(min(100, max(0, $percent)) * 100);

        return intdiv($halalas * $keep + 5000, 10000) / 100;
    }

    /** @param iterable<CashierRecipeItem> $items */
    public static function cost(iterable $items): float
    {
        return (float) collect($items)->sum(fn ($i) => $i->per_unit * (float) ($i->material?->unit_cost ?? 0));
    }

    /** Recipe lines as the app shows them: amounts in the unit of use. */
    public static function recipePayload(iterable $items): array
    {
        return collect($items)->map(function ($i): array {
            $m = $i->material;
            $pack = (float) ($m?->pack_size ?? 0);

            return [
                'material_id' => $i->material_id, 'name' => $m?->name, 'unit' => $m?->unit,
                'per_unit' => $i->per_unit, 'yield' => $i->per_unit > 0 ? round(1 / $i->per_unit, 2) : null,
                'amount' => $i->use_quantity !== null ? (float) $i->use_quantity : round($i->per_unit * ($pack > 0 ? $pack : 1), 5),
                'amount_unit' => $pack > 0 ? $m->use_unit : $m?->unit,
                'cost' => round($i->per_unit * (float) ($m?->unit_cost ?? 0), 3),
            ];
        })->values()->all();
    }

    /**
     * Unit cost of what was sold: an option by its own recipe, else the product's. Options no longer
     * offered still count for the sales they were in.
     *
     * @return array{products: array<int, float>, options: array<int, float>}
     */
    public function costs(int $storeId): array
    {
        $ids = Product::query()->where('store_id', $storeId)->select('id');

        return [
            'products' => CashierRecipeItem::query()->whereIn('product_id', $ids)->with('material')->get()
                ->groupBy('product_id')->map(fn ($g) => round(self::cost($g), 3))->all(),
            'options' => CashierProductOption::query()->where('store_id', $storeId)->with('recipe.material')->get()
                ->keyBy('id')->map(fn ($o) => round(self::cost($o->recipe), 3))->filter()->all(),
        ];
    }

    /** Cost of one sold unit of a receipt line, or null when no recipe tells it. */
    public static function itemCost(array $item, array $costs): ?float
    {
        $option = (int) ($item['option_id'] ?? 0);
        $c = $option > 0 ? ($costs['options'][$option] ?? null) : ($costs['products'][(int) ($item['product_id'] ?? 0)] ?? null);

        return $c > 0 ? (float) $c : null;
    }

    /** The product's own name on a receipt line, without the chosen option. */
    public static function productName(array $item): string
    {
        $name = (string) ($item['name'] ?? '');
        $suffix = ' — '.($item['option_name'] ?? '');

        return ! empty($item['option_name']) && str_ends_with($name, $suffix) ? mb_substr($name, 0, -mb_strlen($suffix)) : $name;
    }

    /**
     * Saves the sheet. Lines of a recipe are {material_id, amount}, the amount in the material's unit of use.
     *
     * @param  array<string, mixed>  $data
     */
    public function save(Store $store, Product $product, array $data): void
    {
        DB::transaction(function () use ($store, $product, $data): void {
            Product::query()->whereKey($product->id)->lockForUpdate()->first();
            $recipes = [...[$data['recipe'] ?? []], ...array_column($data['options'] ?? [], 'recipe')];
            $materialIds = collect($recipes)->flatten(1)->pluck('material_id')->unique();
            $materials = CashierMaterial::query()->where('store_id', $store->id)->whereIn('id', $materialIds)->get()->keyBy('id');
            abort_unless($materials->count() === $materialIds->count(), 422, 'مادة غير موجودة.');

            $row = [
                'store_id' => $store->id, 'shop_price' => $data['shop_price'] ?? null,
                'shop_extra_cost' => $data['shop_extra_cost'] ?? 0, 'online_extra_cost' => $data['online_extra_cost'] ?? 0,
                'made_to_order' => (bool) ($data['made_to_order'] ?? false), 'updated_at' => now(),
            ];
            DB::table('cashier_product_pricing')->updateOrInsert(['product_id' => $product->id], $row);
            CashierRecipeItem::query()->where('product_id', $product->id)->delete();
            foreach ($this->lines($data['recipe'] ?? [], $materials) as $line) {
                CashierRecipeItem::query()->create($line + ['product_id' => $product->id]);
            }

            $keep = [];
            foreach (array_values($data['options'] ?? []) as $n => $o) {
                $option = ! empty($o['id'])
                    ? CashierProductOption::query()->where('product_id', $product->id)->findOrFail($o['id'])
                    : new CashierProductOption(['store_id' => $store->id, 'product_id' => $product->id]);
                $option->fill(['name' => trim($o['name']), 'price' => $o['price'], 'sort' => $n, 'active' => true])->save();
                $keep[] = $option->id;
                CashierOptionRecipeItem::query()->where('option_id', $option->id)->delete();
                foreach ($this->lines($o['recipe'] ?? [], $materials) as $line) {
                    CashierOptionRecipeItem::query()->create($line + ['option_id' => $option->id]);
                }
            }
            // Removed options are only hidden: past receipts still point at them.
            CashierProductOption::query()->where('product_id', $product->id)->whereNotIn('id', $keep)->update(['active' => false]);
        });
    }

    private function lines(array $recipe, Collection $materials): array
    {
        $out = [];
        foreach ($recipe as $l) {
            $m = $materials->get((int) $l['material_id']);
            $pack = (float) ($m->pack_size ?? 0);
            $amount = round((float) $l['amount'], $pack > 0 ? 3 : 5);
            abort_if($amount <= 0, 422, 'حدد كمية «'.$m->name.'».');
            abort_if(isset($out[$m->id]), 422, '«'.$m->name.'» مكررة في الوصفة.');
            $out[$m->id] = ['material_id' => $m->id, 'per_unit' => $pack > 0 ? $amount / $pack : $amount,
                'use_quantity' => $pack > 0 ? $amount : null];
        }

        return array_values($out);
    }

    /** The pack was corrected (18 kg, not 20): recipes written in grams keep their grams. */
    public function repack(CashierMaterial $material): void
    {
        $pack = (float) $material->pack_size;
        foreach ([CashierRecipeItem::class, CashierOptionRecipeItem::class] as $model) {
            $rows = $model::query()->where('material_id', $material->id)->whereNotNull('use_quantity')->get();
            abort_if($pack <= 0 && $rows->isNotEmpty(), 422, 'هذي المادة مستخدمة في وصفات بالجرام أو المل، فلازم تحدد محتوى العبوة.');
            foreach ($rows as $row) {
                $row->update(['per_unit' => (float) $row->use_quantity / $pack]);
            }
        }
    }

    /**
     * How many pieces a month cover the fixed costs (rent, salaries, power…), on the average piece profit
     * of the last 30 days. Null values mean «not known yet».
     */
    public function coverage(Store $store): array
    {
        $fixed = Schema::hasTable('zad_ai_settings') ? ZadAiSettings::fixedTotal(ZadAiSettings::get($store->id)) : 0.0;
        $costs = $this->costs($store->id);
        $settings = $this->settings($store->id);
        $profit = 0.0;
        $units = 0;
        foreach (SaleReceipt::query()->where('store_id', $store->id)->where('status', 'paid')
            ->where('issued_at', '>=', now()->subDays(30))->get(['items', 'sale_type', 'subtotal', 'discount']) as $r) {
            // A discount on the whole bill is shared by its lines.
            $kept = (float) $r->subtotal > 0 ? 1 - (float) $r->discount / (float) $r->subtotal : 1;
            foreach ((array) $r->items as $i) {
                if (($cost = self::itemCost($i, $costs)) === null) {
                    continue;
                }
                $qty = (int) ($i['quantity'] ?? 0);
                $extra = $settings->get((int) ($i['product_id'] ?? 0));
                $extra = $extra ? (float) ($r->sale_type === SaleReceipt::TYPE_PLATFORM ? $extra->online_extra_cost : $extra->shop_extra_cost) : 0.0;
                $profit += (float) ($i['total'] ?? 0) * $kept - ($cost + $extra) * $qty;
                $units += $qty;
            }
        }
        $average = $units > 0 ? round($profit / $units, 2) : null;

        return [
            'fixed_monthly' => $fixed > 0 ? $fixed : null,
            'average_profit' => $average,
            'units' => $fixed > 0 && $average > 0 ? (int) ceil($fixed / $average) : null,
        ];
    }
}
