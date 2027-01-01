<?php

namespace Tests\Feature\Api;

use App\Http\Middleware\EnsureDashboardToken;
use App\Models\Driver;
use App\Models\Order;
use App\Models\OrderSettlement;
use App\Models\ProductiveFamily;
use App\Models\Store;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\DeliveryOperationsService;
use App\Services\OrderSettlementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Every courier has a wallet, and a ride's fee always reaches the one who made it, once. */
class CourierWalletTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private Driver $ahmed;

    protected function setUp(): void
    {
        parent::setUp();
        $family = ProductiveFamily::query()->create(['code' => 'PF-CW1', 'owner_name' => 'أسرة', 'phone' => '0551116661', 'status' => 'approved']);
        $this->store = Store::query()->create(['productive_family_id' => $family->id, 'name_ar' => 'متجر', 'slug' => 'cw1', 'status' => 'active', 'is_open' => true]);
        $this->ahmed = $this->driver('أحمد', '0500000031');
        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_owner' => true])->save();
        $this->withoutMiddleware(EnsureDashboardToken::class);
        Sanctum::actingAs($admin);
    }

    private function driver(string $name, string $phone, string $status = 'active'): Driver
    {
        return Driver::query()->create(['code' => 'CW-'.$phone, 'name' => $name, 'phone' => $phone, 'status' => $status,
            'application_status' => 'approved', 'is_online' => true, 'active_orders_count' => 0]);
    }

    private function order(string $status, string $number = 'CW-1', float $fee = 10): Order
    {
        return Order::query()->forceCreate(['number' => $number, 'store_id' => $this->store->id, 'status' => $status,
            'subtotal' => 40, 'delivery_fee' => $fee, 'discount' => 0, 'tax' => 0, 'total' => 40 + $fee, 'payment_status' => 'paid']);
    }

    private function balance(Driver $driver): array
    {
        $w = Wallet::query()->where('owner_type', Driver::class)->where('owner_id', $driver->id)->sole();

        return [(float) $w->available_balance, (float) $w->pending_balance];
    }

    public function test_a_courier_gets_his_wallet_when_he_is_approved_and_only_one(): void
    {
        $this->assertSame([0.0, 0.0], $this->balance($this->ahmed));
        $new = $this->driver('باكر', '0500000032', 'pending');
        $this->assertSame(0, Wallet::query()->where('owner_type', Driver::class)->where('owner_id', $new->id)->count());
        $new->update(['status' => 'active']);
        $new->update(['status' => 'offline']);
        $new->update(['status' => 'active']);
        $this->assertSame([0.0, 0.0], $this->balance($new));
    }

    public function test_couriers_from_before_get_an_empty_wallet_and_balances_stay(): void
    {
        Wallet::query()->where('owner_id', $this->ahmed->id)->where('owner_type', Driver::class)->delete();
        $rich = $this->driver('سليمان', '0500000033');
        Wallet::query()->where('owner_type', Driver::class)->where('owner_id', $rich->id)->update(['available_balance' => 77]);
        $migration = require database_path('migrations/2027_01_01_000001_open_wallets_for_working_couriers.php');
        $migration->up();
        $migration->up();
        $this->assertSame([0.0, 0.0], $this->balance($this->ahmed));
        $this->assertSame([77.0, 0.0], $this->balance($rich));
    }

    public function test_a_ride_cannot_start_before_its_courier_is_named(): void
    {
        $delivery = app(DeliveryOperationsService::class);
        $order = $this->order(Order::STATUS_READY);
        try {
            $delivery->transition($order, Order::STATUS_PICKED_UP, null, null);
            $this->fail('picked up without a courier');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('حدد المندوب', $e->getMessage());
        }
        $delivery->assign($order->fresh(), $this->ahmed, null);
        $this->assertSame(Order::STATUS_PICKED_UP, $delivery->transition($order->fresh(), Order::STATUS_PICKED_UP, null, null)->status);
        // No delivery fee, no courier to pay: nothing changes.
        $pickup = $this->order(Order::STATUS_READY, 'CW-2', 0);
        $this->assertSame(Order::STATUS_PICKED_UP, $delivery->transition($pickup, Order::STATUS_PICKED_UP, null, null)->status);
    }

    public function test_the_fee_of_a_finished_order_reaches_the_courier_the_owner_names_once(): void
    {
        $order = $this->order(Order::STATUS_DELIVERED);
        $order->forceFill(['delivered_at' => now()->subDays(3)])->save();
        $settlement = app(OrderSettlementService::class)->prepare($order);
        $this->assertSame(OrderSettlement::STATUS_RELEASED, $settlement->status);
        $net = (float) $settlement->driver_net;
        $this->assertGreaterThan(0, $net);
        $familyBefore = DB::table('wallets')->where('owner_type', ProductiveFamily::class)->first();

        $this->getJson('/api/finance/settlements')->assertOk()->assertJsonPath('data.0.driver_missing', true);
        $this->getJson("/api/finance/settlements/{$settlement->id}/couriers")->assertOk()->assertJsonPath('data.0.id', $this->ahmed->id);
        $this->postJson("/api/finance/settlements/{$settlement->id}/courier", ['driver_id' => $this->ahmed->id])->assertOk();

        $this->assertSame([$net, 0.0], $this->balance($this->ahmed));
        $this->assertSame($this->ahmed->id, $order->fresh()->driver_id);
        $this->getJson('/api/finance/settlements')->assertOk()->assertJsonPath('data.0.driver_missing', false)->assertJsonPath('data.0.driver.name', 'أحمد');
        $after = $settlement->fresh();
        foreach (['family_net', 'driver_net', 'platform_total', 'order_total', 'status'] as $same) {
            $this->assertEquals($settlement->{$same}, $after->{$same}, $same);
        }
        $this->assertEquals($familyBefore, DB::table('wallets')->where('owner_type', ProductiveFamily::class)->first());

        // Twice, or to somebody else: refused, and no second payment.
        $other = $this->driver('باكر', '0500000034');
        $this->postJson("/api/finance/settlements/{$settlement->id}/courier", ['driver_id' => $this->ahmed->id])->assertStatus(422);
        $this->postJson("/api/finance/settlements/{$settlement->id}/courier", ['driver_id' => $other->id])->assertStatus(422);
        $this->assertSame([$net, 0.0], $this->balance($this->ahmed));
        $this->assertSame([0.0, 0.0], $this->balance($other));
        $this->assertSame(1, WalletTransaction::query()->where('reference', "SET-{$order->id}-DRIVER")->count());
    }

    public function test_a_waiting_settlement_keeps_the_fee_pending_until_it_is_released(): void
    {
        $order = $this->order(Order::STATUS_DELIVERED);
        $order->forceFill(['delivered_at' => now()])->save();
        $service = app(OrderSettlementService::class);
        $settlement = $service->prepare($order);
        $this->assertSame(OrderSettlement::STATUS_PENDING, $settlement->status);
        $service->attachCourier($settlement, $this->ahmed);
        $net = (float) $settlement->driver_net;
        $this->assertSame([0.0, $net], $this->balance($this->ahmed));
        $service->release($settlement->fresh(), null, true);
        $this->assertSame([$net, 0.0], $this->balance($this->ahmed));
    }
}
