<?php

namespace Tests\Feature\Api;

use App\Models\FamilyStorePlan;
use App\Models\InAppNotification;
use App\Models\Marketer;
use App\Models\MarketerOrder;
use App\Models\MarketerSetting;
use App\Models\MarketMessageSetting;
use App\Models\MarketOffer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PartnerAccount;
use App\Models\PlatformRecord;
use App\Models\ProductiveFamily;
use App\Models\RolePortalRecord;
use App\Models\Store;
use App\Models\User;
use App\Services\App\GoogleIdentityVerifier;
use App\Services\Market\MarketOfferService;
use App\Services\Marketers\MarketerContentService;
use App\Services\Marketers\MarketerLedger;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MarketersTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private ProductiveFamily $family;

    private User $owner;

    private User $user;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        FamilyStorePlan::query()->update(['commission_percent' => 20]);
        DB::table('app_settings')->updateOrInsert(['key' => 'settlements.family_commission_percentage'],
            ['value' => '20', 'created_at' => now(), 'updated_at' => now()]);
        $this->family = ProductiveFamily::create(['code' => 'MK1', 'owner_name' => 'Family', 'phone' => '0500000001', 'status' => 'active']);
        $this->store = Store::create(['productive_family_id' => $this->family->id, 'name_ar' => 'سفرة', 'slug' => 'marketers', 'status' => 'active', 'is_open' => true]);
        $this->owner = User::factory()->create();
        $this->owner->forceFill(['is_platform_owner' => true])->save();
        $this->user = User::factory()->create();
    }

    private function open(): void
    {
        RolePortalRecord::query()->where('role', 'marketer')->where('module', 'contract')->update(['status' => 'published']);
        MarketerSetting::current()->update(['enabled' => true]);
    }

    private function marketer(string $code = 'SAADMK', string $phone = '0533333333', ?User $user = null): Marketer
    {
        $user ??= $this->user;
        Sanctum::actingAs($user);
        $this->postJson('/api/v1/app/marketer', ['name' => 'سعد الحربي', 'nickname' => 'نجم '.$code, 'phone' => $phone])->assertCreated()->assertJsonPath('data.step', 'contract');
        $contract = RolePortalRecord::query()->where('role', 'marketer')->where('module', 'contract')->firstOrFail();
        $this->postJson('/api/v1/app/marketer/portal/contract', ['contract_id' => $contract->id, 'accepted' => true, 'signature_base64' => 'x'])->assertOk();
        $this->postJson('/api/v1/app/marketer/coupon', ['code' => $code])->assertCreated()->assertJsonPath('data.step', 'home');

        return Marketer::query()->where('user_id', $user->id)->firstOrFail();
    }

    private function order(float $subtotal, float $delivery = 20, string $phone = '0555555555'): Order
    {
        $order = Order::create(['number' => 'MK-'.(++$this->seq), 'store_id' => $this->store->id, 'guest_session_id' => 'guest-'.$this->seq,
            'contact_phone' => $phone, 'status' => Order::STATUS_PENDING, 'payment_status' => Order::PAYMENT_UNPAID,
            'subtotal' => $subtotal, 'delivery_fee' => $delivery, 'discount' => 0, 'tax' => 0, 'total' => $subtotal + $delivery]);
        OrderItem::create(['order_id' => $order->id, 'product_name' => 'صنف', 'quantity' => 1, 'unit_price' => $subtotal, 'total' => $subtotal]);

        return $order;
    }

    private function apply(Order $order, string $code): TestResponse
    {
        app('auth')->forgetGuards();

        return $this->withHeader('X-Guest-Session', (string) $order->guest_session_id)
            ->postJson("/api/v1/app/orders/{$order->id}/coupon/apply", ['coupon_code' => $code]);
    }

    private function deliver(Order $order): Order
    {
        $order = $order->fresh();
        $order->update(['payment_status' => Order::PAYMENT_PAID]);
        $order->update(['status' => Order::STATUS_DELIVERED, 'delivered_at' => now()]);

        return $order;
    }

    private function balance(Marketer $m): float
    {
        return app(MarketerLedger::class)->summary($m->fresh())['balance'];
    }

    public function test_it_is_installed_switched_off_and_the_contract_is_a_draft(): void
    {
        $this->getJson('/api/v1/app/marketer/offer')->assertOk()->assertJsonPath('data.open', false);
        Sanctum::actingAs($this->user);
        $this->postJson('/api/v1/app/marketer', ['name' => 'سعد', 'nickname' => 'نجم', 'phone' => '0533333333'])->assertForbidden();
        $this->getJson('/api/admin/marketers')->assertForbidden();

        Sanctum::actingAs($this->owner);
        // The draft must be published before anything opens.
        $this->patchJson('/api/admin/marketers/settings', ['enabled' => true])->assertUnprocessable();
        RolePortalRecord::query()->where('role', 'marketer')->update(['status' => 'published']);
        $this->patchJson('/api/admin/marketers/settings', ['enabled' => true])->assertOk();
        $this->getJson('/api/v1/app/marketer/offer')->assertJsonPath('data.open', true);
    }

    public function test_the_owner_sees_a_marketer_as_soon_as_he_registers(): void
    {
        $this->open();
        Sanctum::actingAs($this->user);
        $this->postJson('/api/v1/app/marketer', ['name' => 'سعد الحربي', 'nickname' => 'نجم العزيزية', 'phone' => '+966 53 333 3333'])->assertCreated();
        $this->postJson('/api/v1/app/marketer/coupon', ['code' => 'SAADMK'])->assertUnprocessable(); // the contract first
        Sanctum::actingAs($this->owner);
        $this->getJson('/api/admin/marketers')->assertOk()->assertJsonPath('data.marketers.0.name', 'سعد الحربي')
            ->assertJsonPath('data.marketers.0.status', 'pending_contract')->assertJsonPath('data.marketers.0.phone', '0533333333');
    }

    public function test_the_coupon_name_is_unique_and_not_confusing(): void
    {
        $this->open();
        PlatformRecord::create(['resource' => 'coupons-offers', 'external_key' => 'NOURA7', 'status' => 'active', 'payload' => ['kind' => 'coupon', 'code' => 'NOURA7']]);
        $m = $this->marketer();
        $this->postJson('/api/v1/app/marketer/coupon', ['code' => 'SECOND'])->assertUnprocessable(); // one each

        foreach (['ZAD20', 'NOURA7', 'nour-a7', 'N0URA7', 'NOURA8', 'SAADMK', 'AB', 'سعد', 'OFFER1'] as $bad) {
            $this->postJson('/api/v1/app/marketer/coupon/check', ['code' => $bad])->assertOk()->assertJsonPath('data.free', false);
        }
        $r = $this->postJson('/api/v1/app/marketer/coupon/check', ['code' => 'NOURA8'])->json('data');
        $this->assertNotEmpty($r['suggestions']);
        $this->postJson('/api/v1/app/marketer/coupon/check', ['code' => $r['suggestions'][0]])->assertJsonPath('data.free', true);
        $this->assertSame('SAADMK', PlatformRecord::query()->find($m->coupon_record_id)->external_key);
    }

    public function test_the_checkout_takes_the_coupon_and_the_commission_is_fixed_on_delivery(): void
    {
        $this->open();
        $m = $this->marketer();
        $order = $this->order(100);
        $this->apply($order, 'saadmk')->assertOk()->assertJsonPath('data.coupon.discount_amount', 5);
        $this->assertSame(115.0, (float) $order->fresh()->total);
        // Not paid yet: not a use.
        $this->assertSame(0, app(MarketerLedger::class)->summary($m)['uses']);

        $order->fresh()->update(['payment_status' => Order::PAYMENT_PAID]);
        $s = app(MarketerLedger::class)->summary($m);
        // (20 commission − 1.50 gateway − 5 discount) × 20٪ = 2.70
        $this->assertSame([1, 2.7, 0.0], [$s['uses'], $s['pending'], $s['balance']]);
        $this->assertTrue(InAppNotification::query()->where('user_id', $m->user_id)->where('title', 'طلب جديد بكوبونك')->exists());

        $this->deliver($order);
        $s = app(MarketerLedger::class)->summary($m);
        $this->assertSame([1, 0.0, 2.7, 10.8], [$s['uses'], $s['pending'], $s['balance'], $s['zad_profit']]);

        // Later changes of the numbers never touch it.
        $m->update(['terms' => [...$m->terms, 'share_percent' => 50]]);
        MarketMessageSetting::current()->update(['gateway_fee' => 9]);
        $this->assertSame(2.7, $this->balance($m));

        $order->fresh()->update(['payment_status' => Order::PAYMENT_REFUNDED]);
        $s = app(MarketerLedger::class)->summary($m);
        $this->assertSame([1, 1, 0.0], [$s['uses'], $s['cancelled_orders'], $s['balance']]); // still shown as a use
    }

    public function test_limits_small_order_own_order_partner_store_and_poor_commission(): void
    {
        $this->open();
        $m = $this->marketer();
        $this->apply($this->order(49.99), 'SAADMK')->assertUnprocessable();
        $this->apply($this->order(80, phone: '+966533333333'), 'SAADMK')->assertUnprocessable();

        $poor = $this->order(60);
        DB::table('orders')->where('id', $poor->id)->update(['family_commission_percent' => 5]);
        $this->apply($poor, 'SAADMK')->assertOk()->assertJsonPath('data.coupon.discount_amount', 1.5); // 3.00 − 1.50, never more
        $none = $this->order(60);
        DB::table('orders')->where('id', $none->id)->update(['family_commission_percent' => 2]);
        $this->apply($none, 'SAADMK')->assertUnprocessable();

        PartnerAccount::unguarded(fn () => PartnerAccount::create(['productive_family_id' => $this->family->id, 'legal_name' => 'شريك', 'status' => 'active']));
        $this->apply($this->order(100), 'SAADMK')->assertUnprocessable();
        $this->assertSame(1, MarketerOrder::query()->where('marketer_id', $m->id)->count());
    }

    public function test_a_better_offer_stays_and_the_marketer_is_still_credited(): void
    {
        $this->open();
        MarketMessageSetting::current()->update(['enabled' => true]);
        MarketOffer::query()->where('kind', 'delivery')->update(['is_active' => true]);
        $m = $this->marketer();
        $order = $this->order(150);
        app(MarketOfferService::class)->applyTo($order);
        $this->apply($order, 'SAADMK')->assertOk()->assertJsonPath('data.coupon.discount_amount', 15);
        $this->assertSame(15.0, (float) $order->fresh()->discount);
        $this->deliver($order);
        $this->assertSame(2.7, $this->balance($m)); // (30 − 1.50 − 15) × 20٪
    }

    public function test_removing_the_code_or_using_another_gives_no_credit(): void
    {
        $this->open();
        PlatformRecord::create(['resource' => 'coupons-offers', 'external_key' => 'WELCOME', 'status' => 'active', 'payload' => ['kind' => 'coupon',
            'code' => 'WELCOME', 'status' => 'active', 'discountType' => 'fixed', 'value' => 6, 'discountScope' => 'subtotal']]);
        $m = $this->marketer();
        $order = $this->order(100);
        $this->apply($order, 'SAADMK')->assertOk();
        $this->apply($order, 'WELCOME')->assertOk();
        $this->assertSame(0, $m->orders()->count());
        $this->apply($order, 'SAADMK')->assertOk();
        $this->withHeader('X-Guest-Session', (string) $order->guest_session_id)->postJson("/api/v1/app/orders/{$order->id}/coupon/remove")->assertOk();
        $this->assertSame(0, $m->orders()->count());
    }

    public function test_the_owner_stops_edits_cancels_and_pays(): void
    {
        $this->open();
        $m = $this->marketer();
        $order = $this->order(400);
        $this->apply($order, 'SAADMK')->assertOk()->assertJsonPath('data.coupon.discount_amount', 10);
        $this->deliver($order); // (80 − 1.5 − 10) × 20٪ = 13.70

        Sanctum::actingAs($this->owner);
        $this->patchJson("/api/admin/marketers/{$m->id}", ['status' => 'suspended'])->assertOk();
        $this->apply($this->order(100), 'SAADMK')->assertUnprocessable();
        Sanctum::actingAs($this->owner);
        $this->patchJson("/api/admin/marketers/{$m->id}", ['status' => 'active', 'code' => 'SAADFOOD', 'discount_percent' => 8])->assertOk();
        $this->apply($this->order(100), 'SAADMK')->assertUnprocessable();
        $this->apply($this->order(100), 'SAADFOOD')->assertOk()->assertJsonPath('data.coupon.discount_amount', 8);

        Sanctum::actingAs($this->owner);
        $this->postJson("/api/admin/marketers/{$m->id}/payouts", ['amount' => 20, 'reference' => 'T1'])->assertUnprocessable();
        $this->postJson("/api/admin/marketers/{$m->id}/payouts", ['amount' => 13.7, 'reference' => 'T1'])->assertCreated();
        $this->postJson("/api/admin/marketers/{$m->id}/payouts", ['amount' => 1, 'reference' => 'T1'])->assertUnprocessable();
        $this->assertSame(0.0, $this->balance($m));
        $this->getJson('/api/admin/marketers')->assertJsonPath('data.totals.sales', 400)->assertJsonPath('data.totals.zad_profit', 54.8)->assertJsonPath('data.totals.paid_out', 13.7);
        $this->getJson("/api/admin/marketers/{$m->id}")->assertOk()->assertJsonCount(1, 'data.orders')->assertJsonCount(1, 'data.payouts');

        $this->patchJson("/api/admin/marketers/{$m->id}", ['new_coupon' => true])->assertOk()->assertJsonPath('data.coupon_code', null);
        $this->assertSame(1, app(MarketerLedger::class)->summary($m->fresh())['uses']); // his history stays
        $this->patchJson("/api/admin/marketers/{$m->id}", ['status' => 'cancelled'])->assertOk();
        Sanctum::actingAs($this->user);
        $this->getJson('/api/v1/app/marketer')->assertJsonPath('data.step', 'cancelled');
    }

    public function test_monthly_goal_is_written_once_and_marked_when_refunded(): void
    {
        $this->open();
        $m = $this->marketer();
        $orders = [];
        for ($i = 0; $i < 6; $i++) {
            $order = $this->order(50);
            $this->apply($order, 'SAADMK')->assertOk();
            $orders[] = $this->deliver($order);
        }
        // 6 × (10 − 1.5 − 2.5) × 20٪ = 7.20, and one goal of 5
        $this->assertSame(12.2, $this->balance($m));
        $orders[0]->update(['payment_status' => Order::PAYMENT_REFUNDED]);
        $this->assertSame(11.0, $this->balance($m));
        $orders[1]->update(['payment_status' => Order::PAYMENT_REFUNDED]);
        $this->assertSame(4.8, $this->balance($m));
        $this->assertSame(1, DB::table('marketer_rewards')->count());
    }

    public function test_payout_goes_to_support_with_the_report_once(): void
    {
        $this->open();
        $m = $this->marketer();
        $this->postJson('/api/v1/app/marketer/payout-request')->assertUnprocessable();
        MarketerSetting::current()->update(['min_payout' => 2]);
        $order = $this->order(100);
        $this->apply($order, 'SAADMK')->assertOk();
        $this->deliver($order);
        Sanctum::actingAs($this->user);
        $this->postJson('/api/v1/app/marketer/payout-request')->assertCreated();
        $this->postJson('/api/v1/app/marketer/payout-request')->assertOk();
        $tickets = PlatformRecord::query()->where('resource', 'support')->get();
        $this->assertCount(1, $tickets);
        $this->assertStringContainsString('2.7 ريال', $tickets[0]->payload['details']);
        $body = $this->getJson('/api/v1/app/marketer')->assertOk()->assertJsonPath('data.payout_requested', true)->getContent();
        // No customer's name or phone, and not ZAD Sync's own profit.
        $this->assertStringNotContainsString('0555555555', $body);
        $this->assertStringNotContainsString('zad_profit', $body);
        $this->assertNotNull($m);
    }

    public function test_the_marketer_page_shares_streak_rank_and_his_own_switch(): void
    {
        $this->open();
        $this->marketer();
        $other = $this->marketer('FAHADEAT', '0544444444', User::factory()->create());
        $order = $this->order(60);
        $this->apply($order, 'FAHADEAT')->assertOk();
        $this->deliver($order);
        Sanctum::actingAs($this->user);
        $category = DB::table('categories')->insertGetId(['name_ar' => 'أكل', 'name_en' => 'Food', 'slug' => 'mk-food', 'created_at' => now(), 'updated_at' => now()]);
        \App\Models\Product::create(['store_id' => $this->store->id, 'category_id' => $category, 'sku' => 'MK-P', 'name_ar' => 'كبسة',
            'price' => 65, 'status' => 'active', 'is_available' => true, 'images' => ['products/kabsa.jpg']]);
        $task = $this->getJson('/api/v1/app/marketer')->json('data.task');
        $this->assertSame('كبسة', $task['product']);
        $this->assertStringContainsString('kabsa.jpg', $task['image']);
        $this->assertStringContainsString('?coupon=SAADMK', $task['text']);
        $this->postJson('/api/v1/app/marketer/shared')->assertOk()->assertJsonPath('data.days', 1);
        $this->postJson('/api/v1/app/marketer/shared')->assertJsonPath('data.days', 1);
        $this->getJson('/api/v1/app/marketer')->assertJsonPath('data.rank.me.place', 2)->assertJsonPath('data.rank.top.0.nickname', $other->nickname)
            ->assertJsonPath('data.level', 'برونزي')->assertJsonPath('data.next_goal.left', 5);
        $this->patchJson('/api/v1/app/marketer', ['coupon_on' => false])->assertOk()->assertJsonPath('data.coupon_on', false);
        $this->apply($this->order(100), 'SAADMK')->assertUnprocessable();
    }

    public function test_reminders_are_at_most_one_a_day_in_the_allowed_hours(): void
    {
        $this->open();
        $m = $this->marketer();
        $content = app(MarketerContentService::class);
        $noon = CarbonImmutable::parse('2026-12-27 12:00', MarketerLedger::ZONE);
        $this->assertNull($content->reminder($m, $noon)); // the owner has not turned them on
        MarketerSetting::current()->update(['messages_enabled' => true]);
        $m->update(['last_seen_at' => $noon->subHour()]);
        $this->assertSame('task', $content->reminder($m, $noon)['kind']);
        $this->assertNull($content->reminder($m, $noon->setTime(21, 0)));
        $this->assertNull($content->reminder($m, $noon->setTime(8, 0)));
        $m->update(['last_message_at' => $noon]);
        $this->assertNull($content->reminder($m, $noon->addHours(4)));
        $this->assertNotNull($content->reminder($m, $noon->addDay()));
        $m->update(['message_frequency' => 'every3']);
        $this->assertNull($content->reminder($m, $noon->addDay()));
        $m->update(['message_frequency' => 'daily', 'unanswered' => 3]);
        $this->assertNull($content->reminder($m, $noon->addDays(4)));
        $m->update(['unanswered' => 0]);
        $this->assertSame('back', $content->reminder($m, $noon->addDays(5))['kind']);
    }

    public function test_google_sign_in_makes_an_account_only_while_registration_is_open(): void
    {
        $this->mock(GoogleIdentityVerifier::class, fn ($mock) => $mock->shouldReceive('verify')->andReturn(['sub' => 'g-1', 'email' => 'saad@example.com', 'name' => 'سعد']));
        $body = ['id_token' => 'x', 'join_type' => 'marketer'];
        $this->postJson('/api/v1/app/auth/google', $body)->assertForbidden();
        $this->open();
        $token = $this->postJson('/api/v1/app/auth/google', $body)->assertOk()->assertJsonPath('next_step', 'complete_marketer_profile')->json('token');
        $this->withToken($token)->getJson('/api/v1/app/marketer')->assertOk()->assertJsonPath('data.step', 'profile');
        app('auth')->forgetGuards();
        $this->postJson('/api/v1/app/auth/google', $body)->assertOk();
        $this->assertSame(1, User::query()->where('email', 'saad@example.com')->count());
    }

    public function test_a_coupons_true_profit_counts_the_gateway_the_discount_and_the_marketer(): void
    {
        $this->open();
        PlatformRecord::create(['resource' => 'coupons-offers', 'external_key' => 'BIG15', 'status' => 'active', 'payload' => ['kind' => 'coupon',
            'code' => 'BIG15', 'status' => 'active', 'discountType' => 'fixed', 'value' => 15, 'discountScope' => 'subtotal']]);
        $this->marketer();
        $loses = $this->order(50); // 10 − 1.50 − 15 = −6.50
        $this->apply($loses, 'BIG15')->assertOk();
        $this->deliver($loses);
        $wins = $this->order(200); // 40 − 1.50 − 15 = 23.50
        $this->apply($wins, 'BIG15')->assertOk();
        $this->deliver($wins);
        $this->apply($this->order(90), 'BIG15')->assertOk(); // not paid: not counted
        $sent = $this->order(100); // 20 − 1.50 − 5 − 2.70 = 10.80
        $this->apply($sent, 'SAADMK')->assertOk();
        $this->deliver($sent);

        Sanctum::actingAs($this->user);
        $this->getJson('/api/admin/market-offers/coupon-profit?code=BIG15')->assertForbidden();
        Sanctum::actingAs($this->owner);
        $this->getJson('/api/admin/market-offers/coupon-profit?code=big15')->assertOk()->assertJsonPath('data.orders', 2)
            ->assertJsonPath('data.losing_orders', 1)->assertJsonPath('data.profit', 17)->assertJsonPath('data.gateway', 3);
        $this->getJson('/api/admin/market-offers/coupon-profit?code=SAADMK')->assertJsonPath('data.profit', 10.8)->assertJsonPath('data.marketer', 2.7);
        $this->getJson('/api/admin/market-offers/coupon-profit?code=NONE')->assertJsonPath('data.orders', 0);
    }
}
