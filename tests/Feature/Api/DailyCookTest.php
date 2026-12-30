<?php

namespace Tests\Feature\Api;

use App\Models\AppProfile;
use App\Models\FamilyCashierGrant;
use App\Models\Product;
use App\Models\ProductiveFamily;
use App\Models\Store;
use App\Models\User;
use App\Services\App\FeatureRollout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** «طبخة اليوم»: what was made is what sells, at the counter and online, and her own stock is never wiped. */
final class DailyCookTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/app/family/cashier';

    private Store $store;

    private Product $rice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('Asia/Riyadh')->setTime(10, 0));
        $family = ProductiveFamily::query()->create(['code' => 'PF-DLY', 'owner_name' => 'محل', 'phone' => '0551115551', 'status' => 'approved']);
        $this->store = Store::query()->create(['productive_family_id' => $family->id, 'name_ar' => 'مطبخ اليوم', 'slug' => 'dly', 'status' => 'active', 'is_open' => true]);
        $owner = User::factory()->create();
        AppProfile::query()->create(['user_id' => $owner->id, 'productive_family_id' => $family->id, 'roles' => ['productive_family'], 'active_mode' => 'productive_family']);
        FamilyCashierGrant::query()->create(['productive_family_id' => $family->id, 'source' => 'owner_grant', 'starts_at' => now()->subMinute(), 'ends_at' => now()->addDays(90)]);
        $this->rice = $this->product('كبسة');
        app(FeatureRollout::class)->save('daily_stock', 'pilot', [$this->store->id], null);
        Sanctum::actingAs($owner);
    }

    private function product(string $name): Product
    {
        return Product::query()->forceCreate(['store_id' => $this->store->id, 'name_ar' => $name, 'price' => 20, 'status' => 'active',
            'is_available' => true, 'preparation_minutes' => 10, 'package_size' => 'small']);
    }

    private function cook(int $qty, array $extra = [], ?Product $p = null): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(self::URL.'/daily-cook', $extra + ['product_id' => ($p ?? $this->rice)->id, 'quantity' => $qty]);
    }

    private function sell(int $qty, ?Product $p = null): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(self::URL.'/sales', ['items' => [['product_id' => ($p ?? $this->rice)->id, 'quantity' => $qty]], 'payment_method' => 'cash', 'channel' => 'shop']);
    }

    private function row(?Product $p = null): array
    {
        return collect($this->getJson(self::URL.'/daily-cook')->assertOk()->json('data.products'))->firstWhere('id', ($p ?? $this->rice)->id);
    }

    public function test_it_sells_what_was_made_and_stops_everywhere(): void
    {
        $this->sell(3)->assertCreated(); // before the first pot nothing limits it
        $this->travel(1)->minutes();
        $this->cook(10)->assertCreated();
        $this->sell(8)->assertCreated();
        $this->sell(3)->assertStatus(422);
        $row = $this->row();
        $this->assertSame([10, 8, 2], [$row['cooked'], $row['sold'], $row['left']]);
        $online = collect($this->getJson("/api/v1/app/stores/{$this->store->id}/products")->assertOk()->json('data.products'))->firstWhere('id', $this->rice->id);
        $this->assertSame(2, $online['stock_left']);

        $this->patchJson(self::URL.'/daily-cook/'.$row['cook_id'], ['cooked' => 7])->assertStatus(422);
        $this->patchJson(self::URL.'/daily-cook/'.$row['cook_id'], ['cooked' => 9])->assertOk();
        $this->assertSame(1, $this->row()['left']);
        $this->cook(5)->assertCreated();
        $this->assertSame([14, 6], [$this->row()['cooked'], $this->row()['left']]);
    }

    public function test_yesterdays_pot_is_cleared_unless_she_keeps_it(): void
    {
        $this->cook(10)->assertCreated();
        $this->travel(1)->days();
        $this->assertTrue($this->row()['from_before']);
        $this->assertSame(10, $this->row()['left']);
        $this->cook(4)->assertCreated();
        $this->assertSame([4, 4], [$this->row()['cooked'], $this->row()['left']]);
        $this->travel(1)->days();
        $this->cook(6, ['keep_leftover' => true])->assertCreated();
        $this->assertSame([6, 4, 10], [$this->row()['cooked'], $this->row()['carried'], $this->row()['left']]);
    }

    public function test_after_midnight_is_still_the_same_day(): void
    {
        $this->travelTo(now('Asia/Riyadh')->setTime(22, 0));
        $this->cook(10)->assertCreated();
        $this->travel(4)->hours();
        $this->assertFalse($this->row()['from_before']);
        $this->travel(4)->hours();
        $this->assertTrue($this->row()['from_before']);
    }

    public function test_closing_sells_nothing_more_and_her_own_stock_stays(): void
    {
        $juice = $this->product('عصير');
        $juice->forceFill(['track_stock' => true, 'stock_quantity' => 30])->save();
        $this->cook(5)->assertCreated();
        $this->cook(5, [], $juice)->assertCreated();
        $this->assertSame(35, $this->row($juice)['left']);
        $this->postJson(self::URL.'/daily-cook/close', ['keep_leftover' => false])->assertOk();
        $this->assertSame(0, (int) $this->rice->fresh()->stock_quantity);
        $this->assertSame(30, (int) $juice->fresh()->stock_quantity);
        $this->sell(1)->assertStatus(422);

        // Out of «طبخة اليوم» each sells the way it did before.
        $this->deleteJson(self::URL.'/daily-cook/products/'.$this->rice->id)->assertOk();
        $this->deleteJson(self::URL.'/daily-cook/products/'.$juice->id)->assertOk();
        $this->assertFalse((bool) $this->rice->fresh()->track_stock);
        $this->assertTrue((bool) $juice->fresh()->track_stock);
        $this->sell(50)->assertCreated();
        $this->cook(2)->assertCreated();
        $this->assertSame(2, $this->row()['left']);
    }

    public function test_it_is_closed_until_opened_for_the_shop(): void
    {
        app(FeatureRollout::class)->save('daily_stock', 'off', [], null);
        $this->cook(5)->assertForbidden();
        $this->getJson(self::URL)->assertJsonPath('data.daily_cook', false);
        $this->sell(2)->assertCreated();
    }
}
