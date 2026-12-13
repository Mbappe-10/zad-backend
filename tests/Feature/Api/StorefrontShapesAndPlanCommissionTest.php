<?php

namespace Tests\Feature\Api;

use App\Models\AppProfile;
use App\Models\Order;
use App\Models\PlatformControl;
use App\Models\ProductiveFamily;
use App\Models\Store;
use App\Models\User;
use App\Services\OrderSettlementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Store shapes and colors are gated by plan and reach the customer as saved;
 * each plan has its own family commission, frozen on the order when it is placed.
 */
final class StorefrontShapesAndPlanCommissionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('settlements.automatic_release_enabled', false);
    }

    private function family(): array
    {
        $tag = bin2hex(random_bytes(4));
        $family = ProductiveFamily::query()->create([
            'code' => 'PF-'.$tag, 'owner_name' => 'أسرة', 'phone' => '05'.random_int(10000000, 99999999), 'status' => 'approved',
        ]);
        $store = Store::query()->create([
            'productive_family_id' => $family->id, 'name_ar' => 'متجر '.$tag, 'slug' => 's-'.$tag,
            'status' => 'active', 'is_open' => true,
        ]);

        return [$family, $store];
    }

    private function owner(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['is_platform_owner' => true])->save();

        return $user;
    }

    private function grant(ProductiveFamily $family, string $plan): void
    {
        Sanctum::actingAs($this->owner());
        $this->postJson("/api/admin/families/{$family->id}/subscription/grants", [
            'plan' => $plan, 'days' => 7, 'reason' => 'اختبار',
        ])->assertCreated();
    }

    private function actAsFamily(ProductiveFamily $family): void
    {
        $member = User::factory()->create();
        AppProfile::query()->create([
            'user_id' => $member->id, 'productive_family_id' => $family->id,
            'roles' => ['productive_family'], 'active_mode' => 'productive_family',
        ]);
        Sanctum::actingAs($member);
    }

    private function order(Store $store, float $subtotal = 100): Order
    {
        return Order::query()->create([
            'number' => 'O-'.strtoupper(bin2hex(random_bytes(4))), 'store_id' => $store->id,
            'status' => Order::STATUS_PENDING, 'payment_status' => Order::PAYMENT_UNPAID,
            'subtotal' => $subtotal, 'delivery_fee' => 0, 'discount' => 0, 'tax' => 0, 'total' => $subtotal,
        ]);
    }

    private function settle(Order $order)
    {
        $order->forceFill(['status' => Order::STATUS_DELIVERED, 'delivered_at' => now()])->save();

        return app(OrderSettlementService::class)->prepare($order->fresh());
    }

    public function test_editor_lists_the_approved_shapes_and_colors(): void
    {
        [$family] = $this->family();
        $this->actAsFamily($family);
        $this->getJson('/api/v1/app/productive-family/storefront')
            ->assertOk()
            ->assertJsonCount(13, 'shape_catalog')
            ->assertJsonCount(10, 'color_catalog');
    }

    public function test_gold_saves_any_shape_and_color_and_the_customer_sees_them(): void
    {
        [$family, $store] = $this->family();
        $this->grant($family, 'gold');
        $this->actAsFamily($family);
        $this->patchJson('/api/v1/app/productive-family/storefront', ['shape' => 'parallax_epic', 'color' => 'royal_navy'])->assertOk();
        $this->patchJson('/api/v1/app/productive-family/storefront', ['shape' => 'magazine'])->assertOk();

        $this->getJson("/api/v1/app/stores/{$store->id}/products")
            ->assertOk()
            ->assertJsonPath('store.design.shape', 'magazine')
            ->assertJsonPath('store.design.color.id', 'royal_navy')
            ->assertJsonPath('store.design.accent_color', '#E9C46A');
    }

    public function test_silver_is_limited_to_shapes_4_8_10_but_gets_every_color(): void
    {
        [$family] = $this->family();
        $this->grant($family, 'silver');
        $this->actAsFamily($family);
        foreach (['magazine', 'cinematic', 'heart_flip'] as $shape) {
            $this->patchJson('/api/v1/app/productive-family/storefront', ['shape' => $shape])->assertOk();
        }
        $this->patchJson('/api/v1/app/productive-family/storefront', ['shape' => 'parallax_epic'])->assertForbidden();
        $this->patchJson('/api/v1/app/productive-family/storefront', ['color' => 'sea_mint'])->assertOk();
    }

    public function test_free_family_cannot_pick_a_shape_or_color_and_shows_the_plain_store(): void
    {
        [$family, $store] = $this->family();
        $this->actAsFamily($family);
        $this->patchJson('/api/v1/app/productive-family/storefront', ['shape' => 'magazine'])->assertForbidden();
        $this->patchJson('/api/v1/app/productive-family/storefront', ['color' => 'sea_mint'])->assertForbidden();
        // A look saved while subscribed is kept but not shown once the store is free.
        $store->forceFill(['storefront_design' => ['shape' => 'magazine', 'color' => 'sea_mint']])->save();
        $this->getJson("/api/v1/app/stores/{$store->id}/products")
            ->assertJsonPath('store.design.shape', null)
            ->assertJsonPath('store.design.color', null)
            ->assertJsonPath('store.design.theme', 'default');
    }

    public function test_unknown_shape_or_color_is_rejected(): void
    {
        [$family] = $this->family();
        $this->grant($family, 'gold');
        $this->actAsFamily($family);
        $this->patchJson('/api/v1/app/productive-family/storefront', ['shape' => 'not_a_shape'])->assertStatus(422);
        $this->patchJson('/api/v1/app/productive-family/storefront', ['color' => 'not_a_color'])->assertStatus(422);
    }

    public function test_plan_commission_is_one_value_edited_from_plans_or_settlements(): void
    {
        Sanctum::actingAs($this->owner());
        $this->patchJson('/api/admin/family-store-plans/gold', ['commission_percent' => 9])->assertOk();
        $this->getJson('/api/finance/settlements/settings')
            ->assertOk()
            ->assertJsonPath('data.plan_commissions.gold', 9)
            ->assertJsonPath('data.plan_commissions.silver', 15)
            ->assertJsonPath('data.plan_commissions.free', 22);

        $this->putJson('/api/finance/settlements/settings', [
            'release_delay_hours' => 24, 'driver_commission_percentage' => 17, 'automatic_release_enabled' => true,
            'plan_commissions' => ['silver' => 14],
        ])->assertOk()->assertJsonPath('data.plan_commissions.silver', 14);
        $this->assertEqualsWithDelta(14, (float) DB::table('family_store_plans')->where('code', 'silver')->value('commission_percent'), 0.001);
    }

    public function test_each_plan_charges_its_own_rate_and_the_rate_is_frozen_on_the_order(): void
    {
        [$goldFamily, $goldStore] = $this->family();
        $this->grant($goldFamily, 'gold');
        [, $freeStore] = $this->family();

        $goldOrder = $this->order($goldStore);
        $freeOrder = $this->order($freeStore);
        $this->assertEqualsWithDelta(10, (float) $goldOrder->fresh()->family_commission_percent, 0.001);
        $this->assertEqualsWithDelta(22, (float) $freeOrder->fresh()->family_commission_percent, 0.001);

        // Changing the plan rate after the order was placed does not touch it.
        DB::table('family_store_plans')->where('code', 'gold')->update(['commission_percent' => 5]);
        $this->assertEqualsWithDelta(10, $this->settle($goldOrder)->family_commission, 0.001);
        $this->assertEqualsWithDelta(22, $this->settle($freeOrder)->family_commission, 0.001);
    }

    public function test_plan_rate_wins_over_the_control_center_platform_rate(): void
    {
        PlatformControl::query()->updateOrCreate(['section' => 'finance'], ['value' => ['commissionsEnabled' => true, 'platformCommissionPercent' => 30]]);
        [$family, $store] = $this->family();
        $this->grant($family, 'silver');

        $this->assertEqualsWithDelta(15, $this->settle($this->order($store))->family_commission, 0.001);
    }

    public function test_order_placed_before_plan_rates_uses_the_current_plan_rate(): void
    {
        [$family, $store] = $this->family();
        $this->grant($family, 'silver');
        $order = $this->order($store);
        DB::table('orders')->where('id', $order->id)->update(['family_commission_percent' => null]);

        $this->assertEqualsWithDelta(15, $this->settle($order)->family_commission, 0.001);
    }
}
