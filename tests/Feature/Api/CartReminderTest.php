<?php

namespace Tests\Feature\Api;

use App\Jobs\Notifications\SendCartReminderPushJob;
use App\Models\AppGuestSession;
use App\Models\CartReminder;
use App\Models\CartSnapshot;
use App\Models\FamilyStorePlan;
use App\Models\InAppNotification;
use App\Models\MarketMessageSetting;
use App\Models\NotificationDeviceToken;
use App\Models\NotificationPreference;
use App\Models\Order;
use App\Models\OrderCouponUsage;
use App\Models\PartnerAccount;
use App\Models\Product;
use App\Models\ProductiveFamily;
use App\Models\Store;
use App\Models\User;
use App\Services\App\GuestSessionAuthenticator;
use App\Services\Market\CartReminderService;
use App\Services\Market\MarketOfferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CartReminderTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private Product $product;

    private AppGuestSession $guest;

    private array $headers;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-27 15:00', 'Asia/Riyadh'));
        FamilyStorePlan::query()->update(['commission_percent' => 20]);
        DB::table('app_settings')->updateOrInsert(['key' => 'settlements.family_commission_percentage'],
            ['value' => '20', 'created_at' => now(), 'updated_at' => now()]);
        $family = ProductiveFamily::create(['code' => 'CR1', 'owner_name' => 'Family', 'phone' => '0500000001', 'status' => 'active']);
        $this->store = Store::create(['productive_family_id' => $family->id, 'name_ar' => 'سفرة', 'slug' => 'cart-reminder', 'status' => 'active', 'is_open' => true]);
        $category = DB::table('categories')->insertGetId(['name_ar' => 'أكل', 'name_en' => 'Food', 'slug' => 'cart-food', 'created_at' => now(), 'updated_at' => now()]);
        $this->product = Product::create(['store_id' => $this->store->id, 'name_ar' => 'كبسة', 'sku' => 'CR1', 'category_id' => $category, 'price' => 60, 'status' => 'active', 'is_available' => true]);
        $this->guest = AppGuestSession::query()->create(['device_id' => 'cart-device', 'last_seen_at' => now()]);
        [$token] = app(GuestSessionAuthenticator::class)->issue($this->guest);
        $this->guest->forceFill(['session_token_expires_at' => now()->addYear()])->save();
        $this->headers = ['X-Guest-Session' => (string) $this->guest->id, GuestSessionAuthenticator::HEADER => $token, 'X-Device-ID' => 'cart-device'];
    }

    private function switchOn(array $more = []): void
    {
        MarketMessageSetting::current()->update(['cart_enabled' => true, ...$more]);
    }

    private function saysYes(array $reader, bool $offers = true): void
    {
        $key = isset($reader['user_id']) ? 'user:'.$reader['user_id'] : 'guest:'.$reader['guest_session_id'];
        NotificationPreference::query()->create([...$reader, 'actor_key' => $key, 'in_app_enabled' => true, 'push_enabled' => true, 'marketing_enabled' => $offers]);
        NotificationDeviceToken::query()->create([...$reader, 'token_hash' => hash('sha256', 't'.(++$this->seq)), 'token_ciphertext' => 'token-'.$this->seq,
            'platform' => 'android', 'permission_granted' => true, 'push_enabled' => true, 'marketing_enabled' => $offers, 'last_seen_at' => now()]);
    }

    private function cart(int $quantity = 2): void
    {
        $this->withHeaders($this->headers)->putJson('/api/v1/app/cart-state', ['items' => $quantity === 0 ? []
            : [['product_id' => $this->product->id, 'quantity' => $quantity]]])->assertNoContent();
    }

    private function remind(): int
    {
        return app(CartReminderService::class)->run();
    }

    private function guestIs(): array
    {
        return ['guest_session_id' => (string) $this->guest->id];
    }

    private function order(float $subtotal, bool $paid = false, float $delivery = 25): Order
    {
        return Order::create(['number' => 'CR-'.(++$this->seq), 'store_id' => $this->store->id, 'guest_session_id' => (string) $this->guest->id,
            'contact_phone' => '0555555555', 'status' => Order::STATUS_PENDING, 'payment_status' => $paid ? Order::PAYMENT_PAID : Order::PAYMENT_UNPAID,
            'subtotal' => $subtotal, 'delivery_fee' => $delivery, 'discount' => 0, 'tax' => 0, 'total' => $subtotal + $delivery]);
    }

    public function test_it_is_installed_switched_off_and_keeps_nothing(): void
    {
        $this->saysYes($this->guestIs());
        $this->cart();
        $this->assertSame(0, CartSnapshot::query()->count());
        $this->travel(2)->hours();
        $this->assertSame(0, $this->remind());
    }

    public function test_a_left_cart_gets_one_reminder_in_thirty_days(): void
    {
        $this->switchOn();
        $this->saysYes($this->guestIs());
        $this->cart();
        $this->assertSame(120.0, CartSnapshot::query()->sole()->subtotal);
        $this->travel(30)->minutes();
        $this->assertSame(0, $this->remind(), 'he may still be choosing');
        $this->travel(31)->minutes();
        $this->assertSame(1, $this->remind());
        $note = InAppNotification::query()->sole();
        $this->assertSame('/cart', $note->action_url);
        $this->assertStringContainsString('سفرة', $note->body);
        $this->assertStringNotContainsString('{', $note->body);
        $this->assertStringNotContainsString('التوصيل', $note->body, 'no promise unless the owner switched it on');
        Queue::assertPushed(SendCartReminderPushJob::class, 1);

        // Changing the cart next week does not bring a second one; next month may.
        $this->assertSame(0, $this->remind());
        $this->travel(7)->days();
        $this->cart(3);
        $this->travel(2)->hours();
        $this->assertSame(0, $this->remind());
        $this->travel(29)->days();
        $this->cart(1);
        $this->travel(2)->hours();
        $this->assertSame(1, $this->remind());
    }

    public function test_only_people_who_said_yes_to_offers(): void
    {
        $this->switchOn();
        $this->saysYes($this->guestIs(), offers: false);
        $this->cart();
        $this->travel(2)->hours();
        $this->assertSame(0, $this->remind());
        $this->assertSame(0, InAppNotification::query()->count());
    }

    public function test_no_reminder_at_night_or_after_paying_or_after_emptying_the_cart(): void
    {
        $this->switchOn();
        $this->saysYes($this->guestIs());
        $this->cart();
        $this->travelTo(Carbon::parse('2026-12-27 23:30', 'Asia/Riyadh'));
        $this->assertSame(0, $this->remind());
        $this->travelTo(Carbon::parse('2026-12-28 11:00', 'Asia/Riyadh'));
        $this->order(120, paid: true);
        $this->assertSame(0, $this->remind());
        $this->cart(0);
        $this->assertSame(0, CartSnapshot::query()->count());
    }

    public function test_partner_stores_are_left_alone(): void
    {
        $this->switchOn();
        $this->saysYes($this->guestIs());
        PartnerAccount::unguarded(fn () => PartnerAccount::create(['productive_family_id' => $this->store->productive_family_id, 'legal_name' => 'شريك', 'status' => 'active']));
        $this->cart();
        $this->travel(2)->hours();
        $this->assertSame(0, $this->remind());
    }

    public function test_the_promised_delivery_is_kept_for_one_order(): void
    {
        $this->switchOn(['cart_offer_enabled' => true]);
        $this->saysYes($this->guestIs());
        $this->cart();
        // Nobody else, and nothing before the reminder.
        $this->assertSame(0.0, app(MarketOfferService::class)->applyTo($this->order(150)));
        Order::query()->delete();
        $this->travel(2)->hours();
        $this->assertSame(1, $this->remind());
        $this->assertStringContainsString('لين 19 ريال', InAppNotification::query()->sole()->body);

        // Switching it off later does not break a promise already sent.
        MarketMessageSetting::current()->update(['cart_enabled' => false, 'cart_offer_enabled' => false]);
        $this->assertSame(0.0, app(MarketOfferService::class)->applyTo($this->order(149)));
        $order = $this->order(150);
        $this->assertSame(19.0, app(MarketOfferService::class)->applyTo($order));
        $this->assertEquals(156, $order->fresh()->total);
        $this->assertSame('التوصيل علينا لين 19 ريال', app(MarketOfferService::class)->summary($order)['title']);

        // Once paid it is used up, and the owner sees the result.
        $order->update(['payment_status' => Order::PAYMENT_PAID]);
        OrderCouponUsage::query()->where('order_id', $order->id)->update(['status' => 'consumed']);
        $this->assertSame(0.0, app(MarketOfferService::class)->applyTo($this->order(200)));
        $this->remind();
        $this->assertSame(['sent' => 1, 'returned' => 1, 'sales' => 150.0, 'cost' => 19.0], app(CartReminderService::class)->results());
    }

    public function test_the_promise_ends_after_its_days(): void
    {
        $this->switchOn(['cart_offer_enabled' => true]);
        $this->saysYes($this->guestIs());
        $this->cart();
        $this->travel(2)->hours();
        $this->remind();
        $this->travel(4)->days();
        $this->assertSame(0.0, app(MarketOfferService::class)->applyTo($this->order(150)));
    }

    public function test_a_signed_in_customer_is_matched_to_his_phones_orders(): void
    {
        $this->switchOn(['cart_offer_enabled' => true]);
        $this->cart(); // before signing in
        $user = User::factory()->create();
        $this->saysYes(['user_id' => $user->id]);
        Sanctum::actingAs($user);
        $this->cart();
        $this->assertSame('user:'.$user->id, CartSnapshot::query()->sole()->actor_key);
        $this->travel(2)->hours();
        $this->assertSame(1, $this->remind());
        $this->assertSame($user->id, (int) InAppNotification::query()->sole()->user_id);
        $this->assertSame((string) $this->guest->id, CartReminder::query()->sole()->guest_session_id);
        $this->assertSame(19.0, app(MarketOfferService::class)->applyTo($this->order(150)));
    }

    public function test_the_owner_controls_it_and_cannot_switch_on_a_losing_offer(): void
    {
        $owner = User::factory()->create();
        $owner->forceFill(['is_platform_owner' => true])->save();
        Sanctum::actingAs($owner);
        $url = '/api/admin/market-offers';
        $this->getJson($url)->assertOk()->assertJsonPath('data.settings.cart_enabled', false)->assertJsonPath('data.cart_results.sent', 0);
        $this->patchJson($url.'/settings', ['cart_enabled' => true, 'cart_title' => 'نسيت سلتك؟', 'cart_after_minutes' => 90])
            ->assertOk()->assertJsonPath('data.cart_title', 'نسيت سلتك؟');
        $this->patchJson($url.'/settings', ['cart_offer_enabled' => true, 'cart_min_subtotal' => 60, 'cart_delivery_cap' => 19])->assertStatus(422);
        $this->assertFalse(MarketMessageSetting::current()->cart_offer_enabled);
        $this->patchJson($url.'/settings', ['cart_from_hour' => 20, 'cart_to_hour' => 10])->assertStatus(422);
    }
}
