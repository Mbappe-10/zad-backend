<?php

namespace Tests\Feature\Api;

use App\Models\Product;
use App\Models\ProductiveFamily;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The home feed must not run more queries just because a store has more products. */
class BootstrapQueryBudgetTest extends TestCase
{
    use RefreshDatabase;

    public function test_home_feed_queries_do_not_grow_with_products(): void
    {
        $stores = collect(range(1, 3))->map(function (int $i) {
            $family = ProductiveFamily::query()->create(['code' => 'PF-Q'.$i, 'owner_name' => 'أسرة '.$i, 'phone' => '05500000'.$i.$i, 'status' => 'approved']);

            return Store::query()->create(['productive_family_id' => $family->id, 'name_ar' => 'متجر '.$i, 'slug' => 'q-store-'.$i, 'status' => 'active', 'is_open' => true]);
        });

        $few = $this->countBootstrapQueries($stores, 2);
        $many = $this->countBootstrapQueries($stores, 6);

        fwrite(STDERR, "\nbootstrap queries: 6 products={$few}, 18 products={$many}\n");
        $this->assertLessThanOrEqual($few + 2, $many, 'each extra product should not add queries');
    }

    private function countBootstrapQueries($stores, int $perStore): int
    {
        foreach ($stores as $store) {
            $have = Product::query()->where('store_id', $store->id)->count();
            for ($n = $have; $n < $perStore; $n++) {
                Product::query()->forceCreate([
                    'store_id' => $store->id, 'name_ar' => 'صنف '.$store->id.'-'.$n, 'price' => 10 + $n, 'status' => 'active',
                    'is_available' => true, 'preparation_minutes' => 5, 'package_size' => 'small', 'images' => [],
                ]);
            }
        }
        Cache::flush();
        $this->getJson('/api/v1/app/bootstrap')->assertOk(); // warm the 60s catalog cache

        $count = 0;
        DB::listen(function () use (&$count): void {
            $count++;
        });
        $this->getJson('/api/v1/app/bootstrap')->assertOk();
        DB::flushQueryLog();

        return $count;
    }
}
