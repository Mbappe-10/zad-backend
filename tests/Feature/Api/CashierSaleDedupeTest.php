<?php

namespace Tests\Feature\Api;

use App\Models\FamilyStoreGrant;
use App\Models\AppProfile;
use App\Models\PlatformControl;
use App\Models\Product;
use App\Models\ProductiveFamily;
use App\Models\SaleReceipt;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CashierSaleDedupeTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $plan = \App\Models\FamilyStorePlan::query()->where('code', 'cashier_pro')->first();
        $plan?->update(['capabilities' => array_replace((array) $plan->capabilities, ['trial_enabled' => false])]);
        Storage::fake('r2_contracts');
        $family = ProductiveFamily::query()->create(['code' => 'PF-DEDUP', 'owner_name' => 'أسرة', 'phone' => '0551114444', 'status' => 'approved']);
        $this->store = Store::query()->create(['productive_family_id' => $family->id, 'name_ar' => 'سوبو', 'slug' => 'dedupe-store', 'status' => 'active', 'is_open' => true]);
        $user = User::factory()->create();
        AppProfile::query()->create(['user_id' => $user->id, 'productive_family_id' => $family->id, 'roles' => ['productive_family'], 'active_mode' => 'productive_family']);
        PlatformControl::query()->create(['section' => 'family_subscriptions', 'value' => ['enabled' => true]]);
        FamilyStoreGrant::query()->create(['productive_family_id' => $family->id, 'plan_code' => 'gold', 'source' => 'owner_grant', 'starts_at' => now()->subMinute(), 'ends_at' => now()->addDays(10)]);
        $this->product = Product::query()->forceCreate(['store_id' => $this->store->id, 'name_ar' => 'حبحبوه', 'price' => 25, 'status' => 'active', 'is_available' => true, 'preparation_minutes' => 10, 'package_size' => 'small']);
        Sanctum::actingAs($user);
    }

    private function sell(?string $key, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/app/family/cashier/sales', array_replace([
            'items' => [['product_id' => $this->product->id, 'quantity' => 2]], 'payment_method' => 'cash', 'channel' => 'shop',
        ], $extra), $key ? ['X-Sale-Key' => $key] : []);
    }

    private function receipts(): int
    {
        return SaleReceipt::query()->where('store_id', $this->store->id)->count();
    }

    public function test_the_same_checkout_sent_twice_issues_one_invoice(): void
    {
        $first = $this->sell('aaaaaaaaaaaaaaaa1111')->assertCreated()->assertHeader('X-Sale-Dedupe', '1');
        $again = $this->sell('aaaaaaaaaaaaaaaa1111')->assertCreated()->assertHeader('X-Sale-Dedupe', '1');
        $this->assertSame($first->json('data.number'), $again->json('data.number'));
        $this->assertSame(1, $this->receipts());
        $this->sell('bbbbbbbbbbbbbbbb2222')->assertCreated();
        $this->assertSame(2, $this->receipts());
    }

    public function test_older_app_builds_without_a_key_sell_as_before(): void
    {
        $this->sell(null)->assertCreated();
        $this->sell(null)->assertCreated();
        $this->assertSame(2, $this->receipts());
        $this->assertSame(0, DB::table('cashier_sale_requests')->count());
    }

    public function test_a_refused_sale_frees_its_key(): void
    {
        $this->sell('cccccccccccccccc3333', ['payment_method' => 'nope'])->assertStatus(422);
        $this->sell('cccccccccccccccc3333')->assertCreated();
        $this->assertSame(1, $this->receipts());
    }

    public function test_an_unfinished_first_attempt_is_never_sold_twice(): void
    {
        $this->sell('dddddddddddddddd4444')->assertCreated();
        DB::table('cashier_sale_requests')->update(['response' => null, 'status' => null]);
        $this->sell('dddddddddddddddd4444')->assertStatus(409)->assertJsonPath('code', 'sale_in_progress');
        $this->assertSame(1, $this->receipts());
    }

    public function test_polling_screens_cannot_use_up_the_sale_limit(): void
    {
        config(['zad_runtime.rate_limits.api' => 3, 'zad_runtime.rate_limits.cashier' => 3]);
        for ($i = 0; $i < 3; $i++) {
            $this->getJson('/api/v1/app/family/cashier/products')->assertOk();
        }
        $this->getJson('/api/v1/app/family/cashier/products')->assertStatus(429);
        $this->sell('eeeeeeeeeeeeeeee5555')->assertCreated();
    }
}
