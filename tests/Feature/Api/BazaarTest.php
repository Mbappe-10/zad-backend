<?php

namespace Tests\Feature\Api;

use App\Models\AppProfile;
use App\Models\CashierBazaar;
use App\Models\FamilyCashierGrant;
use App\Models\Product;
use App\Models\ProductiveFamily;
use App\Models\Store;
use App\Models\User;
use App\Services\App\FeatureRollout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** «وضع المعارض»: only the fair's own sales and costs, and an honest net. */
final class BazaarTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/app/family/cashier';

    private Store $store;

    private Product $cake;

    protected function setUp(): void
    {
        parent::setUp();
        [$owner, $this->store] = $this->shop('BZR', '0551116661');
        $this->cake = Product::query()->forceCreate(['store_id' => $this->store->id, 'name_ar' => 'كيك', 'price' => 30, 'status' => 'active',
            'is_available' => true, 'preparation_minutes' => 10, 'package_size' => 'small']);
        app(FeatureRollout::class)->save('bazaar_mode', 'pilot', [$this->store->id], null);
        Sanctum::actingAs($owner);
    }

    /** @return array{User, Store} */
    private function shop(string $code, string $phone): array
    {
        $family = ProductiveFamily::query()->create(['code' => 'PF-'.$code, 'owner_name' => 'محل', 'phone' => $phone, 'status' => 'approved']);
        $store = Store::query()->create(['productive_family_id' => $family->id, 'name_ar' => 'محل '.$code, 'slug' => strtolower($code), 'status' => 'active', 'is_open' => true]);
        $user = User::factory()->create();
        AppProfile::query()->create(['user_id' => $user->id, 'productive_family_id' => $family->id, 'roles' => ['productive_family'], 'active_mode' => 'productive_family']);
        FamilyCashierGrant::query()->create(['productive_family_id' => $family->id, 'source' => 'owner_grant', 'starts_at' => now()->subMinute(), 'ends_at' => now()->addDays(90)]);

        return [$user, $store];
    }

    private function sell(int $qty, ?int $bazaar = null, string $method = 'cash'): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(self::URL.'/sales', ['items' => [['product_id' => $this->cake->id, 'quantity' => $qty]], 'payment_method' => $method, 'channel' => 'shop', 'bazaar_id' => $bazaar]);
    }

    public function test_the_fair_counts_its_own_sales_and_costs(): void
    {
        $id = $this->postJson(self::URL.'/bazaars', ['name' => 'معرض الشتاء'])->assertCreated()->json('data.id');
        $this->postJson(self::URL.'/bazaars', ['name' => 'ثاني'])->assertStatus(422);
        $this->sell(1)->assertCreated(); // the shop at the same time
        $this->sell(5, $id)->assertCreated();
        $this->sell(5, $id, 'network')->assertCreated();
        $this->postJson(self::URL."/bazaars/{$id}/costs", ['category' => 'rent', 'amount' => 120])->assertCreated();
        $r = $this->getJson(self::URL."/bazaars/{$id}")->assertOk()->json('data');
        $this->assertEquals([2, 300, 120, 180], [$r['sales_count'], $r['sales_total'], $r['costs_total'], $r['net']]);
        $this->assertSame(['كيك'], $r['goods_unknown']);
        $this->assertDatabaseHas('cashier_expenses', ['store_id' => $this->store->id, 'bazaar_id' => $id, 'category' => 'rent', 'amount' => 120]);
        $this->assertDatabaseHas('sale_receipts', ['bazaar_id' => $id, 'channel' => 'bazaar']);
        $this->assertEquals(330, $this->getJson(self::URL.'/day')->json('data.direct_total'));

        $this->postJson(self::URL."/bazaars/{$id}/close")->assertOk();
        $this->sell(1, $id)->assertStatus(422);
        $this->getJson(self::URL.'/bazaars')->assertOk()->assertJsonPath('data.current', null)->assertJsonPath('data.past.0.id', $id);
    }

    public function test_another_shops_fair_is_out_of_reach_and_a_closed_feature_starts_none(): void
    {
        [, $other] = $this->shop('BZO', '0551116662');
        $theirs = CashierBazaar::query()->create(['store_id' => $other->id, 'name' => 'لهم', 'opened_at' => now()]);
        $this->getJson(self::URL.'/bazaars/'.$theirs->id)->assertNotFound();
        $this->sell(1, $theirs->id)->assertStatus(422);
        app(FeatureRollout::class)->save('bazaar_mode', 'off', [], null);
        $this->postJson(self::URL.'/bazaars', ['name' => 'معرض'])->assertForbidden();
        $this->getJson(self::URL)->assertJsonPath('data.bazaar', false);
    }
}
