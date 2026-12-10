<?php

namespace Tests\Feature\Api;

use App\Models\FamilyStoreGrant;
use App\Models\ProductiveFamily;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Home feed: gold stores' products first, then silver, then free — each carries its tier. */
class HomeTierOrderTest extends TestCase
{
    use RefreshDatabase;

    private function store(string $code, ?string $plan): int
    {
        $family = ProductiveFamily::query()->create(['code' => 'PF-'.$code, 'owner_name' => $code, 'phone' => '055'.str_pad((string) crc32($code) % 10000000, 7, '0', STR_PAD_LEFT), 'status' => 'approved']);
        $store = Store::query()->create(['productive_family_id' => $family->id, 'name_ar' => 'متجر '.$code, 'slug' => 'st-'.strtolower($code), 'status' => 'active', 'is_open' => true]);
        if ($plan) {
            FamilyStoreGrant::query()->create(['productive_family_id' => $family->id, 'plan_code' => $plan, 'source' => 'owner_grant',
                'starts_at' => now()->subMinute(), 'ends_at' => now()->addDays(30)]);
        }

        return DB::table('products')->insertGetId(['store_id' => $store->id, 'name_ar' => 'منتج '.$code, 'price' => 10,
            'status' => 'active', 'is_available' => true, 'updated_at' => now()->subMinutes(match ($plan) { 'gold' => 30, 'silver' => 20, default => 1 })]);
    }

    public function test_every_product_is_shown_with_its_tier(): void
    {
        $free = $this->store('FREE', null);
        $silver = $this->store('SILVER', 'silver');
        $gold = $this->store('GOLD', 'gold');

        $products = $this->getJson('/api/v1/app/bootstrap')->assertOk()->json('featured_products');
        $this->assertEqualsCanonicalizing([$gold, $silver, $free], array_column($products, 'id'));

        $tiers = array_column($products, 'tier', 'id');
        $this->assertSame(['gold' => 'gold', 'silver' => 'silver', 'free' => 'free'],
            [$gold => $tiers[$gold], $silver => $tiers[$silver], $free => $tiers[$free]]);
    }

    public function test_gold_rises_to_the_top_in_some_windows_while_free_takes_turns_too(): void
    {
        $free = $this->store('FREE', null);
        $gold = $this->store('GOLD', 'gold');

        $topIds = [];
        for ($window = 0; $window < 60; $window++) {
            \Illuminate\Support\Facades\Cache::flush();
            \Carbon\Carbon::setTestNow(now()->startOfDay()->addSeconds($window * 600));
            $products = $this->getJson('/api/v1/app/bootstrap')->assertOk()->json('featured_products');
            $topIds[] = $products[0]['id'];
        }
        \Carbon\Carbon::setTestNow();

        $this->assertContains($gold, $topIds);
        $this->assertContains($free, $topIds);
    }
}
