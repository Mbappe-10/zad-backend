<?php

namespace Tests\Feature\Api;

use App\Http\Middleware\EnsureDashboardToken;
use App\Models\AppProfile;
use App\Models\CashierCourierJob;
use App\Models\DeliveryPricingRule;
use App\Models\Driver;
use App\Models\FamilyCashierGrant;
use App\Models\Order;
use App\Models\Payout;
use App\Models\Product;
use App\Models\ProductiveFamily;
use App\Models\SaleReceipt;
use App\Models\Store;
use App\Models\User;
use App\Models\Wallet;
use App\Services\App\FeatureRollout;
use App\Services\App\ShopWalletService;
use App\Services\DeliveryOperationsService;
use App\Services\FinancialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** A shop fills its wallet, asks for a Zad Sync courier with a sale, and every riyal has one place. */
final class CashierCourierTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/app/family/cashier';

    private Store $store;

    private User $owner;

    private User $admin;

    private Product $box;

    private Driver $driver;

    private User $driverUser;

    protected function setUp(): void
    {
        parent::setUp();
        $family = ProductiveFamily::query()->create(['code' => 'PF-CC1', 'owner_name' => 'سعد الشاورما', 'phone' => '0551113351', 'status' => 'approved']);
        $this->store = Store::query()->create(['productive_family_id' => $family->id, 'name_ar' => 'شاورما السعد', 'slug' => 'cc1', 'status' => 'cashier_only', 'is_open' => true]);
        $this->store->forceFill(['pickup_latitude' => 21.42, 'pickup_longitude' => 39.82, 'pickup_address' => 'العزيزية'])->save();
        $this->owner = User::factory()->create();
        AppProfile::query()->create(['user_id' => $this->owner->id, 'productive_family_id' => $family->id, 'roles' => ['productive_family'], 'active_mode' => 'productive_family']);
        FamilyCashierGrant::query()->create(['productive_family_id' => $family->id, 'source' => 'owner_grant', 'starts_at' => now()->subMinute(), 'ends_at' => now()->addDays(90)]);
        $this->box = Product::query()->forceCreate(['store_id' => $this->store->id, 'name_ar' => 'شاورما', 'price' => 50, 'status' => 'active',
            'is_available' => true, 'preparation_minutes' => 10, 'package_size' => 'small']);
        $this->driverUser = User::factory()->create();
        $this->driver = Driver::query()->create(['user_id' => $this->driverUser->id, 'code' => 'CC-DRV', 'name' => 'فهد', 'phone' => '0500000021', 'status' => 'active',
            'application_status' => 'approved', 'is_online' => true, 'active_orders_count' => 0]);
        AppProfile::query()->create(['user_id' => $this->driverUser->id, 'driver_id' => $this->driver->id, 'roles' => ['driver'], 'active_mode' => 'driver']);
        DeliveryPricingRule::query()->create(['name' => 'عام', 'base_fee' => 5, 'per_km_fee' => 0.75, 'minimum_fee' => 0, 'surge_multiplier' => 1, 'priority' => 1, 'is_active' => true]);
        DB::table('app_settings')->where('key', 'settlements.driver_commission_percentage')->update(['value' => json_encode(10)]);
        app(FeatureRollout::class)->save('cashier_courier', 'pilot', [$this->store->id], null);
        app(ShopWalletService::class)->saveBank(['bank_name' => 'بنك', 'account_name' => 'زاد سينك', 'iban' => 'SA0380000000608010167519', 'minimum' => 50, 'maximum' => 5000], null);
        $this->admin = User::factory()->create(['is_platform_owner' => true]);
        Sanctum::actingAs($this->owner);
    }

    private function deposit(float $amount): void
    {
        $service = app(ShopWalletService::class);
        $service->confirmTopup($service->requestTopup($this->store, $amount, 'سعد', $this->owner->id), $amount, $this->admin->id);
    }

    private function price(): float
    {
        return (float) $this->postJson(self::URL.'/couriers/quote', ['latitude' => 21.45, 'longitude' => 39.85, 'size' => 'small'])->assertOk()->json('data.price');
    }

    private function sell(array $delivery = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(self::URL.'/sales', ['items' => [['product_id' => $this->box->id, 'quantity' => 1]], 'payment_method' => 'cash', 'channel' => 'shop',
            'customer_name' => 'أبو خالد', 'customer_phone' => '0559998877',
            'delivery' => $delivery + ['mode' => 'zad', 'fee' => 15, 'latitude' => 21.45, 'longitude' => 39.85, 'size' => 'small', 'note' => 'شقة 4', 'expected_price' => $this->price()]]);
    }

    private function balance(): array
    {
        return ShopWalletService::parts(app(ShopWalletService::class)->wallet($this->store)->fresh());
    }

    public function test_the_price_is_the_markets_price_and_a_change_reaches_the_cashier(): void
    {
        $q = $this->postJson(self::URL.'/couriers/quote', ['latitude' => 21.45, 'longitude' => 39.85, 'size' => 'small'])->assertOk()->json('data');
        $this->assertEqualsWithDelta(5 + 0.75 * $q['distance_km'], $q['price'], 0.02);
        DeliveryPricingRule::query()->update(['per_km_fee' => 1.5]);
        $this->assertGreaterThan($q['price'], $this->price());
        // The old price on the screen is not charged at the new one.
        $this->deposit(100);
        $this->sell(['expected_price' => $q['price']])->assertStatus(409);
        $this->assertSame(0, SaleReceipt::query()->count());
        $this->assertSame(100.0, $this->balance()['total']);
    }

    public function test_a_transfer_is_added_only_when_the_owner_confirms_it(): void
    {
        $this->postJson(self::URL.'/couriers/topups', ['amount' => 20, 'sender_name' => 'سعد'])->assertStatus(422);
        $id = $this->postJson(self::URL.'/couriers/topups', ['amount' => 200, 'sender_name' => 'سعد'])->assertCreated()
            ->assertJsonPath('topup.status', 'pending')->assertJsonPath('data.wallet.balance.total', 0)->json('topup.id');
        $token = fn (User $u) => $u->createToken(EnsureDashboardToken::TOKEN_NAME, [EnsureDashboardToken::ABILITY], now()->addHour())->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($token(User::factory()->create()))->postJson("/api/admin/wallets/topups/{$id}/confirm", ['amount' => 200])->assertForbidden();
        $this->app['auth']->forgetGuards();
        $admin = $token($this->admin);
        $this->withToken($admin)->getJson('/api/admin/wallets/topups')->assertOk()->assertJsonPath('data.pending', 1)
            ->assertJsonPath('data.topups.0.store_name', 'شاورما السعد')->assertJsonPath('data.topups.0.cashier_only', true);
        // The bank shows 190: what arrived is what is added.
        $this->withToken($admin)->postJson("/api/admin/wallets/topups/{$id}/confirm", ['amount' => 190])->assertOk();
        $this->withToken($admin)->postJson("/api/admin/wallets/topups/{$id}/confirm", ['amount' => 190])->assertStatus(409);
        $this->assertSame(['total' => 190.0, 'deposit' => 190.0, 'sales' => 0.0, 'pending' => 0.0], $this->balance());
        $this->withToken($admin)->getJson('/api/admin/wallets?search='.urlencode('شاورما'))->assertOk()
            ->assertJsonPath('data.0.account_kind', 'cashier')->assertJsonPath('data.0.store_name', 'شاورما السعد')->assertJsonPath('data.0.deposit_balance', 190);
        $this->withToken($admin)->putJson('/api/admin/wallets/topups/bank', ['bank_name' => 'بنك', 'account_name' => 'زاد', 'iban' => 'SA03 8000 0000 6080 1016 7510', 'minimum' => 50, 'maximum' => 100])->assertStatus(422);
        $this->withToken($admin)->putJson('/api/admin/wallets/topups/bank', ['bank_name' => 'بنك', 'account_name' => 'زاد', 'iban' => 'SA03 8000 0000 6080 1016 7519', 'minimum' => 50, 'maximum' => 100])->assertOk();
    }

    public function test_without_enough_money_there_is_no_sale_and_no_ride(): void
    {
        $this->sell()->assertStatus(422);
        $this->assertSame([0, 0, 0], [SaleReceipt::query()->count(), Order::query()->count(), CashierCourierJob::query()->count()]);
    }

    public function test_the_ride_goes_to_a_courier_like_any_order_and_everyone_gets_his_part(): void
    {
        $this->deposit(100);
        $price = $this->price();
        $sale = $this->sell()->assertCreated()->assertJsonPath('data.total', 65)->assertJsonPath('data.courier.status', 'ready');
        $this->assertStringContainsString('/d/', $sale->json('data.whatsapp.text'));
        $this->assertSame(round(100 - $price, 2), $this->balance()['deposit']);
        $order = Order::query()->sole();
        $this->assertSame(['courier', 'paid', '0559998877'], [$order->kind, $order->payment_status, $order->contact_phone]);
        // One receipt, the shop's own; the ride is not one of its market orders.
        $this->assertSame(1, SaleReceipt::query()->count());
        $this->getJson('/api/v1/app/family/overview')->assertOk()->assertJsonPath('data.orders_count', 0);

        Sanctum::actingAs($this->driverUser);
        $offer = $this->getJson('/api/v1/app/driver/task-offers')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.store_name', 'شاورما السعد')->assertJsonPath('data.0.from_cashier', true)->json('data.0');
        $this->postJson("/api/v1/app/driver/task-offers/{$order->id}/accept", ['offer_expires_at' => $offer['expires_at']])->assertOk();
        Sanctum::actingAs($this->owner);
        $this->postJson(self::URL.'/couriers/'.CashierCourierJob::query()->value('id').'/cancel')->assertStatus(422);

        $delivery = app(DeliveryOperationsService::class);
        $delivery->transition($order->fresh(), Order::STATUS_PICKED_UP, null, null);
        $this->get('/d/'.CashierCourierJob::query()->value('public_token'))->assertOk()->assertSee('استلمه المندوب');
        $delivery->transition($order->fresh(), Order::STATUS_DELIVERING, null, null);
        $code = $order->deliveryVerification()->value('code');
        $this->get('/d/'.CashierCourierJob::query()->value('public_token'))->assertOk()->assertSee($code)->assertSee('فهد');
        $delivery->transition($order->fresh(), Order::STATUS_DELIVERED, null, null);
        $settlement = $order->fresh()->settlement;
        $this->assertEqualsWithDelta($price * 0.1, (float) $settlement->platform_total, 0.01);
        $this->assertEqualsWithDelta($price * 0.9, (float) $settlement->driver_net, 0.01);
        $this->assertSame(0.0, (float) $settlement->family_net);
        $this->assertEqualsWithDelta($price * 0.9, (float) Wallet::query()->where('owner_type', Driver::class)->value('pending_balance'), 0.01);
        $this->assertSame(1, SaleReceipt::query()->count());
        $this->get('/d/'.str_repeat('x', 40))->assertNotFound();
    }

    public function test_a_cancelled_ride_goes_back_once_to_where_it_came_from(): void
    {
        $this->deposit(100);
        $wallet = app(ShopWalletService::class)->wallet($this->store);
        // Sales money beside a small deposit: the deposit goes first.
        app(FinancialService::class)->credit($wallet, 40, 'order_settlement_family', 'مبيعات', null, null);
        Wallet::query()->whereKey($wallet->id)->update(['available_balance' => 44, 'deposit_balance' => 4]);
        $price = $this->price();
        $this->sell(['ready_in' => 20])->assertCreated()->assertJsonPath('data.courier.status', 'preparing');
        $this->assertSame([0.0, round(44 - $price, 2)], [$this->balance()['deposit'], $this->balance()['sales']]);
        $job = CashierCourierJob::query()->sole();
        $this->artisan('courier:release');
        $this->assertSame('preparing', $job->order()->value('status'));
        $this->travel(21)->minutes();
        $this->artisan('courier:release');
        $this->assertSame('ready', $job->order()->value('status'));
        $this->postJson(self::URL."/couriers/{$job->id}/cancel")->assertOk()->assertJsonPath('data.jobs.0.refunded', true);
        $this->assertSame([4.0, 40.0], [$this->balance()['deposit'], $this->balance()['sales']]);
        app(ShopWalletService::class)->refund($job, null);
        $this->assertSame(44.0, $this->balance()['total']);
    }

    public function test_only_sales_money_is_withdrawn(): void
    {
        $this->deposit(100);
        $wallet = app(ShopWalletService::class)->wallet($this->store);
        app(FinancialService::class)->credit($wallet, 30, 'order_settlement_family', 'مبيعات', null, null);
        try {
            app(FinancialService::class)->requestPayout($wallet, ['amount' => 90], null);
            $this->fail('A deposit was withdrawn.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString('المبيعات', $e->getMessage());
        }
        $this->assertSame(0, Payout::query()->count());
    }

    public function test_it_is_closed_until_opened_and_another_shop_cannot_touch_it(): void
    {
        $this->deposit(100);
        $this->sell()->assertCreated();
        $job = CashierCourierJob::query()->value('id');
        $family = ProductiveFamily::query()->create(['code' => 'PF-CC2', 'owner_name' => 'ثاني', 'phone' => '0551113352', 'status' => 'approved']);
        Store::query()->create(['productive_family_id' => $family->id, 'name_ar' => 'ثاني', 'slug' => 'cc2', 'status' => 'active', 'is_open' => true]);
        $other = User::factory()->create();
        AppProfile::query()->create(['user_id' => $other->id, 'productive_family_id' => $family->id, 'roles' => ['productive_family'], 'active_mode' => 'productive_family']);
        Sanctum::actingAs($other);
        $this->getJson(self::URL.'/couriers')->assertForbidden();
        $this->postJson(self::URL."/couriers/{$job}/cancel")->assertNotFound();
        app(FeatureRollout::class)->save('cashier_courier', 'off', [], null);
        Sanctum::actingAs($this->owner);
        $this->getJson(self::URL)->assertJsonPath('data.couriers', true);
        $this->getJson(self::URL.'/couriers')->assertOk()->assertJsonPath('data.open', false)->assertJsonCount(1, 'data.jobs');
        $this->postJson(self::URL.'/couriers/quote', ['latitude' => 21.45, 'longitude' => 39.85, 'size' => 'small'])->assertForbidden();
    }
}
