<?php

namespace Tests\Feature\Api;

use App\Models\AppGuestSession;
use App\Models\AppProfile;
use App\Models\InAppNotification;
use App\Models\Order;
use App\Models\OrderSchedule;
use App\Models\PlatformControl;
use App\Models\ProductiveFamily;
use App\Models\Store;
use App\Models\User;
use App\Services\App\GuestSessionAuthenticator;
use App\Services\VehiclePricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

/** The family's answers on a paid order, and the time left between two orders of one family. */
final class FamilyOrderChoicesTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private User $familyUser;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Carbon::setTestNow('2026-12-27 12:00:00'); // 3:00 pm in Riyadh
        config()->set('zad_routing.enabled', false);
        $pricing = Mockery::mock(VehiclePricingService::class);
        $pricing->shouldReceive('quote')->andReturn(5.0);
        $this->app->instance(VehiclePricingService::class, $pricing);

        $family = ProductiveFamily::create(['code' => 'FC1', 'owner_name' => 'Family', 'phone' => '0500000000', 'status' => 'active']);
        $this->store = Store::create(['productive_family_id' => $family->id, 'name_ar' => 'سفرة', 'slug' => 'choices', 'status' => 'active',
            'is_open' => true, 'pickup_address' => 'x', 'pickup_latitude' => 21.4225, 'pickup_longitude' => 39.8262]);
        $this->familyUser = User::factory()->create();
        AppProfile::create(['user_id' => $this->familyUser->id, 'productive_family_id' => $family->id, 'roles' => ['family'], 'active_mode' => 'family']);
        $this->owner = User::factory()->create();
        $this->owner->forceFill(['is_platform_owner' => true])->save();
    }

    private function control(array $value): void
    {
        PlatformControl::query()->updateOrCreate(['section' => 'orders_sales'], ['value' => $value]);
    }

    private function guest(string $device = 'dev-1'): AppGuestSession
    {
        return AppGuestSession::query()->create(['device_id' => $device, 'last_seen_at' => now()]);
    }

    private function paidOrder(string $time, string $number = 'ZAD-1', array $extra = []): Order
    {
        $order = Order::create($extra + ['number' => $number, 'store_id' => $this->store->id, 'guest_session_id' => $this->guest('d-'.$number)->id,
            'status' => 'pending', 'payment_status' => 'paid', 'subtotal' => 45, 'total' => 50]);
        OrderSchedule::create(['order_id' => $order->id, 'delivery_at' => Carbon::parse($time, 'UTC'), 'occasion' => 'طلب مجدول', 'family_status' => 'confirmed']);

        return $order;
    }

    private function checkout(string $deliveryAt, string $device)
    {
        $guest = $this->guest($device);
        [$token] = app(GuestSessionAuthenticator::class)->issue($guest);
        $productId = DB::table('products')->insertGetId(['store_id' => $this->store->id, 'name_ar' => 'كبسة', 'price' => 20, 'status' => 'active',
            'is_available' => true, 'created_at' => now(), 'updated_at' => now()]);

        return $this->withHeaders(['X-Guest-Session' => (string) $guest->id, GuestSessionAuthenticator::HEADER => $token, 'X-Device-ID' => $device])
            ->postJson('/api/v1/app/orders', ['guest_session_id' => (string) $guest->id, 'device_id' => $device,
                'checkout_request_id' => (string) Str::uuid(), 'contact_phone' => '0500000011', 'store_id' => $this->store->id,
                'distance_km' => 0, 'latitude' => 21.43, 'longitude' => 39.83, 'address' => ['label' => 'x'],
                'schedule' => ['delivery_at' => $deliveryAt], 'items' => [['product_id' => $productId, 'quantity' => 1]]]);
    }

    public function test_apology_is_on_and_extension_is_off_until_the_dashboard_says_otherwise(): void
    {
        Sanctum::actingAs($this->familyUser);
        $this->getJson('/api/v1/app/family/preparation-options')->assertOk()
            ->assertJsonPath('data.apology_enabled', true)->assertJsonPath('data.extension_enabled', false);

        $order = $this->paidOrder('2026-12-27 15:00:00');
        $this->postJson("/api/v1/app/family/orders/{$order->id}/preparation-decision",
            ['kind' => 'extension', 'extra_minutes' => 10, 'compensation_sar' => 3, 'reason' => 'نحتاج وقت'])->assertStatus(409);
        $this->assertDatabaseCount('order_preparation_decisions', 0);

        $this->control(['familyExtensionEnabled' => true, 'familyApologyEnabled' => false]);
        $this->getJson('/api/v1/app/family/preparation-options')->assertOk()
            ->assertJsonPath('data.apology_enabled', false)->assertJsonPath('data.extension_enabled', true);
    }

    public function test_apology_tells_customer_and_owner_stops_the_order_and_the_owner_can_withdraw_it(): void
    {
        $order = $this->paidOrder('2026-12-27 15:00:00');
        Sanctum::actingAs($this->familyUser);
        $url = "/api/v1/app/family/orders/{$order->id}";
        $this->postJson("{$url}/preparation-decision", ['kind' => 'unable_to_fulfill', 'reason' => 'خلص الدجاج'])->assertCreated();

        $this->assertSame(1, InAppNotification::where('guest_session_id', $order->guest_session_id)->where('title', 'اعتذرت الأسرة عن طلبك')->count());
        $this->assertStringContainsString('خلص الدجاج', (string) InAppNotification::where('user_id', $this->owner->id)->value('body'));
        $this->getJson($url)->assertOk()->assertJsonPath('data.apology_reason', 'خلص الدجاج');
        $this->postJson("{$url}/transition", ['status' => 'preparing', 'fulfillment_mode' => 'live_preparation'])->assertStatus(422);
        $this->postJson("{$url}/preparation-decision", ['kind' => 'unable_to_fulfill', 'reason' => 'مرة ثانية'])->assertStatus(409);

        Sanctum::actingAs($this->owner);
        $this->postJson("/api/admin/orders/{$order->id}/family-apology/withdraw")->assertOk();
        $this->postJson("/api/admin/orders/{$order->id}/family-apology/withdraw")->assertStatus(409);
        $this->assertDatabaseHas('order_preparation_decisions', ['order_id' => $order->id, 'status' => 'withdrawn', 'reason' => 'خلص الدجاج']);

        Sanctum::actingAs($this->familyUser);
        $this->getJson($url)->assertOk()->assertJsonPath('data.apology_reason', null);
        $this->postJson("{$url}/transition", ['status' => 'preparing', 'fulfillment_mode' => 'live_preparation'])->assertOk();
    }

    public function test_declined_time_of_a_paid_order_reaches_the_owner(): void
    {
        $order = $this->paidOrder('2026-12-27 15:00:00');
        Sanctum::actingAs($this->familyUser);
        $this->postJson("/api/v1/app/family/orders/{$order->id}/schedule-decision", ['decision' => 'declined', 'reason' => 'مشغولين'])->assertOk();
        $this->assertStringContainsString('مشغولين', (string) InAppNotification::where('user_id', $this->owner->id)->value('body'));
    }

    public function test_gap_is_off_by_default(): void
    {
        $this->paidOrder('2026-12-27 15:00:00');
        $this->getJson('/api/v1/app/order-rules?store_id='.$this->store->id)->assertOk()
            ->assertJsonPath('data.schedule_gap_minutes', 0)->assertJsonPath('data.busy_times', []);
        $this->checkout('2026-12-27T15:00:00Z', 'c1')->assertCreated();
    }

    public function test_second_customer_gets_the_first_time_after_the_gap(): void
    {
        $this->control(['scheduleGapMinutes' => 60]);
        $this->paidOrder('2026-12-27 15:00:00'); // 6:00 pm
        $this->getJson('/api/v1/app/order-rules?store_id='.$this->store->id)->assertOk()
            ->assertJsonPath('data.schedule_gap_minutes', 60)->assertJsonCount(1, 'data.busy_times');

        $refused = $this->checkout('2026-12-27T15:30:00Z', 'c1')->assertStatus(422);
        $this->assertStringContainsString('7:00 مساءً', (string) json_encode($refused->json(), JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, Order::count()); // the refused order left nothing behind

        $this->checkout('2026-12-27T14:00:00Z', 'c2')->assertCreated(); // 5:00 pm is free
        $this->checkout('2026-12-27T16:00:00Z', 'c3')->assertCreated(); // 7:00 pm is free
        // c3 is still paying: its time is held, then released when it never pays.
        $this->checkout('2026-12-27T16:00:00Z', 'c4')->assertStatus(422);
        Carbon::setTestNow(now()->addMinutes(11));
        $this->checkout('2026-12-27T16:00:00Z', 'c5')->assertCreated();
    }

    public function test_cancelled_declined_and_other_stores_leave_the_time_free(): void
    {
        $this->control(['scheduleGapMinutes' => 60]);
        $this->paidOrder('2026-12-27 15:00:00', 'ZAD-1', ['status' => 'cancelled']);
        $declined = $this->paidOrder('2026-12-27 15:00:00', 'ZAD-2');
        OrderSchedule::where('order_id', $declined->id)->update(['family_status' => 'declined']);
        $otherFamily = ProductiveFamily::create(['code' => 'FC2', 'owner_name' => 'Other', 'phone' => '0500000001', 'status' => 'active']);
        $other = Store::create(['productive_family_id' => $otherFamily->id, 'name_ar' => 'ثاني', 'slug' => 'other', 'status' => 'active']);
        $this->paidOrder('2026-12-27 15:00:00', 'ZAD-3', ['store_id' => $other->id]);

        $this->checkout('2026-12-27T15:00:00Z', 'c1')->assertCreated();
    }
}
