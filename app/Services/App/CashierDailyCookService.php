<?php

namespace App\Services\App;

use App\Models\CashierDailyCook;
use App\Models\Product;
use App\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «طبخة اليوم»: she writes how much she made, and the product stops selling at the counter and online
 * when it runs out. It is the same live stock as «المخزون», filled every morning.
 */
class CashierDailyCookService
{
    /** Kitchens sell past midnight: the new day starts at five in the morning. */
    private const DAY_STARTS = 5;

    private static ?bool $ready = null;

    public function __construct(
        private readonly CashierZadService $cashier,
        private readonly FeatureRollout $rollout,
        private readonly CashierInventoryService $inventory,
    ) {}

    public function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('cashier_daily_cooks');
    }

    public function open(Store $store): bool
    {
        return $this->ready() && $this->rollout->on('daily_stock', $store) && $this->inventory->active($store)
            && (bool) ($this->cashier->entitlement($store->productiveFamily)['features']['daily_stock'] ?? false);
    }

    public function today(): string
    {
        return now('Asia/Riyadh')->subHours(self::DAY_STARTS)->toDateString();
    }

    /** Adds to today's pot. What is left from an earlier day is sold on only when she says so. */
    public function cook(Store $store, Product $product, int $quantity, bool $keepLeftover, ?string $staff): CashierDailyCook
    {
        return DB::transaction(function () use ($store, $product, $quantity, $keepLeftover, $staff): CashierDailyCook {
            $locked = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $row = CashierDailyCook::query()->where(['store_id' => $store->id, 'product_id' => $locked->id, 'day' => $this->today()])->first();
            if ($row === null) {
                $before = $this->lastOpen($store->id, $locked->id);
                if ($before !== null) {
                    $this->finish($before, $locked, $keepLeftover);
                }
                $tracked = (bool) $locked->track_stock;
                if (! $tracked) {
                    $locked->forceFill(['track_stock' => true, 'stock_quantity' => 0])->save();
                }
                $row = CashierDailyCook::query()->create(['store_id' => $store->id, 'product_id' => $locked->id, 'day' => $this->today(),
                    'cooked' => 0, 'carried' => (int) $locked->fresh()->stock_quantity,
                    'was_tracked' => $this->wasTracked($store->id, $locked->id) ?? $tracked, 'staff_name' => $staff]);
            }
            if (! $locked->fresh()->track_stock) {
                $locked->forceFill(['track_stock' => true, 'stock_quantity' => 0])->save();
            }
            $row->forceFill(['closed_at' => null, 'leftover' => null, 'released' => false, 'cooked' => $row->cooked + $quantity])->save();
            $this->inventory->moveProduct($locked->id, $quantity, 'cook', 'cook-'.$row->id);

            return $row;
        });
    }

    /** She typed it wrong: what was already sold stays sold. */
    public function correct(CashierDailyCook $row, int $cooked): void
    {
        DB::transaction(function () use ($row, $cooked): void {
            $product = Product::query()->whereKey($row->product_id)->lockForUpdate()->firstOrFail();
            $row->refresh();
            abort_if($row->closed_at !== null, 422, 'هذي الطبخة مقفلة.');
            $change = $cooked - $row->cooked;
            abort_if((int) $product->stock_quantity + $change < 0, 422, 'انباع أكثر من هذا. أقل رقم تقدر تكتبه '.($row->cooked - (int) $product->stock_quantity).'.');
            $row->forceFill(['cooked' => $cooked])->save();
            $change !== 0 && $this->inventory->moveProduct($product->id, $change, 'cook_fix', 'cook-'.$row->id);
        });
    }

    /** End of the day: nothing left for sale until the next pot, or keep selling what is left. */
    public function close(Store $store, bool $keepLeftover): void
    {
        foreach (CashierDailyCook::query()->where('store_id', $store->id)->whereNull('closed_at')->get() as $row) {
            DB::transaction(function () use ($row, $keepLeftover): void {
                $product = Product::query()->whereKey($row->product_id)->lockForUpdate()->first();
                $product && $this->finish($row, $product, $keepLeftover);
            });
        }
    }

    /** The product leaves «طبخة اليوم» and sells the way it did before. */
    public function release(Store $store, Product $product): void
    {
        DB::transaction(function () use ($store, $product): void {
            $locked = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            $rows = CashierDailyCook::query()->where('store_id', $store->id)->where('product_id', $locked->id);
            $tracked = $this->wasTracked($store->id, $locked->id);
            abort_if($tracked === null, 404);
            (clone $rows)->whereNull('closed_at')->update(['closed_at' => now(), 'leftover' => (int) $locked->stock_quantity]);
            (clone $rows)->update(['released' => true]);
            if (! $tracked) {
                $locked->forceFill(['track_stock' => false, 'stock_quantity' => null])->save();
            }
        });
    }

    public function board(Store $store): array
    {
        $today = $this->today();
        $rows = CashierDailyCook::query()->where('store_id', $store->id)->where(fn ($q) => $q->where('day', $today)->orWhereNull('closed_at'))
            ->orderByDesc('day')->get()->unique('product_id')->keyBy('product_id');
        $usual = CashierDailyCook::query()->where('store_id', $store->id)->where('day', '<', $today)->where('day', '>=', now()->subDays(30)->toDateString())
            ->selectRaw('product_id, max(day) as last_day')->groupBy('product_id')->pluck('last_day', 'product_id');
        $screens = app(CashierScreenService::class);

        $products = Product::query()->where('store_id', $store->id)->whereNull('deleted_at')->where('status', '!=', 'archived')
            ->when(Schema::hasColumn('products', 'partner_family_product_id'), fn ($q) => $q->whereNull('partner_family_product_id'))
            ->orderBy('name_ar')->get()->map(function (Product $p) use ($rows, $today, $usual, $screens): array {
                $row = $rows->get($p->id);
                $isToday = $row !== null && (string) substr((string) $row->day, 0, 10) === $today;

                return ['id' => $p->id, 'name' => $p->name_ar, 'image_url' => $screens->productPayload($p)['image_url'],
                    'cook_id' => $isToday ? $row->id : null, 'cooked' => $isToday ? $row->cooked : null, 'carried' => $isToday ? $row->carried : 0,
                    'closed' => $isToday && $row->closed_at !== null,
                    'left' => $row !== null && $row->closed_at === null && $p->track_stock ? (int) $p->stock_quantity : null,
                    // An earlier pot nobody closed: it is still for sale.
                    'from_before' => $row !== null && ! $isToday,
                    'sold' => $isToday ? $this->sold($row) : null,
                    'usual' => $usual->has($p->id)];
            })->values();

        return ['day' => $today, 'products' => $products];
    }

    private function sold(CashierDailyCook $row): int
    {
        return (int) abs((int) DB::table('cashier_stock_moves')->where('product_id', $row->product_id)->whereIn('reason', ['sale_quick', 'sale_online'])
            ->where('created_at', '>=', $row->created_at)->when($row->closed_at, fn ($q) => $q->where('created_at', '<=', $row->closed_at))->sum('change'));
    }

    private function finish(CashierDailyCook $row, Product $locked, bool $keep): void
    {
        $left = (int) $locked->stock_quantity;
        // A quantity she already kept in «المخزون» before the pot is hers and stays.
        $over = max(0, $left - ($row->was_tracked ? $row->carried : 0));
        if (! $keep && $over > 0 && $locked->track_stock) {
            $this->inventory->moveProduct($locked->id, -$over, 'cook_leftover', 'cook-'.$row->id);
            $locked->refresh();
        }
        $row->forceFill(['closed_at' => now(), 'leftover' => $left])->save();
    }

    private function lastOpen(int $storeId, int $productId): ?CashierDailyCook
    {
        return CashierDailyCook::query()->where('store_id', $storeId)->where('product_id', $productId)->whereNull('closed_at')->latest('day')->first();
    }

    /** How the product was before its first pot since it last left «طبخة اليوم»; null = not in it. */
    private function wasTracked(int $storeId, int $productId): ?bool
    {
        $last = CashierDailyCook::query()->where('store_id', $storeId)->where('product_id', $productId)->where('released', false)->latest('id')->first();

        return $last?->was_tracked;
    }
}
