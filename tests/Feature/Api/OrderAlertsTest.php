<?php

namespace Tests\Feature\Api;

use App\Jobs\Notifications\SendOrderAlertPushJob;
use App\Models\AppProfile;
use App\Models\InAppNotification;
use App\Models\NotificationDeviceToken;
use App\Models\Order;
use App\Models\ProductiveFamily;
use App\Models\Store;
use App\Models\User;
use App\Services\Notifications\FcmClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class OrderAlertsTest extends TestCase
{
    use RefreshDatabase;

    private User $family;

    private User $owner;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $family = ProductiveFamily::create(['code' => 'F1', 'owner_name' => 'Family', 'phone' => '0500000000', 'status' => 'active']);
        $this->store = Store::create(['productive_family_id' => $family->id, 'name_ar' => 'سفرة', 'slug' => 'alerts', 'status' => 'active']);
        $this->family = User::factory()->create();
        AppProfile::create(['user_id' => $this->family->id, 'productive_family_id' => $family->id]);
        $this->owner = User::factory()->create();
        $this->owner->forceFill(['is_platform_owner' => true])->save();
        foreach ([$this->family, $this->owner] as $user) {
            NotificationDeviceToken::create(['user_id' => $user->id, 'token_hash' => hash('sha256', (string) $user->id),
                'token_ciphertext' => 'tok-'.$user->id, 'platform' => 'android', 'permission_granted' => true, 'push_enabled' => true]);
        }
    }

    private function order(string $payment = 'unpaid'): Order
    {
        return Order::create(['number' => 'ZAD-1', 'store_id' => $this->store->id, 'status' => 'pending', 'payment_status' => $payment, 'total' => 50]);
    }

    private function alerts(User $user): array
    {
        return InAppNotification::query()->where('user_id', $user->id)->orderBy('id')->pluck('title')->all();
    }

    public function test_unpaid_order_is_silent_and_payment_rings_the_family_once(): void
    {
        $order = $this->order();
        $this->artisan('orders:alerts')->assertSuccessful();
        $this->assertSame([], $this->alerts($this->family));

        $order->update(['payment_status' => 'paid']);
        $this->artisan('orders:alerts')->assertSuccessful();

        $this->assertSame(['عندك طلب جديد مدفوع 🔔'], $this->alerts($this->family));
        $this->assertSame('/family/orders', InAppNotification::query()->first()->action_url);
        Queue::assertPushed(SendOrderAlertPushJob::class, 1);
    }

    public function test_family_gets_one_reminder_then_the_owner_is_told(): void
    {
        $order = $this->order();
        $order->update(['payment_status' => 'paid']);

        $this->travel(11)->minutes();
        $this->artisan('orders:alerts');
        $this->artisan('orders:alerts');
        $this->assertCount(2, $this->alerts($this->family));
        $this->assertSame([], $this->alerts($this->owner));

        $this->travel(10)->minutes();
        $this->artisan('orders:alerts');
        $this->artisan('orders:alerts');
        $this->assertCount(2, $this->alerts($this->family));
        $this->assertCount(1, $this->alerts($this->owner));
    }

    public function test_accepting_stops_the_reminders(): void
    {
        $order = $this->order();
        $order->update(['payment_status' => 'paid']);
        $order->update(['status' => 'accepted', 'accepted_at' => now()]);
        $this->travel(30)->minutes();
        $this->artisan('orders:alerts');
        $this->assertCount(1, $this->alerts($this->family));
        $this->assertSame([], $this->alerts($this->owner));
    }

    public function test_scheduled_order_asks_for_the_date_and_stops_after_the_answer(): void
    {
        $order = $this->order();
        DB::table('order_schedules')->insert(['order_id' => $order->id, 'family_status' => 'pending', 'delivery_at' => now()->addDays(2), 'occasion' => 'عزيمة']);
        $order->update(['payment_status' => 'paid']);
        $this->assertStringContainsString('واقبل الجدولة', InAppNotification::query()->where('user_id', $this->family->id)->first()->body);

        DB::table('order_schedules')->where('order_id', $order->id)->update(['family_status' => 'confirmed']);
        $this->travel(30)->minutes();
        $this->artisan('orders:alerts');
        $this->assertCount(1, $this->alerts($this->family));
    }

    public function test_ready_order_without_a_courier_reaches_the_owner(): void
    {
        $order = $this->order();
        $order->update(['payment_status' => 'paid']);
        $order->update(['status' => 'ready', 'ready_at' => now()]);
        $this->assertSame([], $this->alerts($this->owner));
        $this->travel(11)->minutes();
        $this->artisan('orders:alerts');
        $this->artisan('orders:alerts');
        $this->assertCount(1, $this->alerts($this->owner));
    }

    public function test_partner_store_orders_are_left_alone(): void
    {
        \App\Models\PartnerAccount::query()->create(['productive_family_id' => $this->store->productive_family_id,
            'legal_name' => 'بيت سوبو', 'status' => 'active', 'zad_commission_rate' => 5]);
        $order = $this->order();
        $order->update(['payment_status' => 'paid']);
        $this->assertSame([], $this->alerts($this->family));
    }

    public function test_push_is_never_sent_to_a_phone_that_changed_owner(): void
    {
        $order = $this->order();
        $order->update(['payment_status' => 'paid']);
        $note = InAppNotification::query()->where('user_id', $this->family->id)->firstOrFail();
        $device = NotificationDeviceToken::query()->where('user_id', $this->family->id)->firstOrFail();

        $fcm = $this->mock(FcmClient::class);
        $fcm->shouldReceive('send')->once()->andReturn(['accepted' => true, 'message_id' => 'm']);
        app()->call([new SendOrderAlertPushJob($note->id, $device->id), 'handle']);

        $device->update(['user_id' => $this->owner->id]);
        app()->call([new SendOrderAlertPushJob($note->id, $device->id), 'handle']);
    }
}
