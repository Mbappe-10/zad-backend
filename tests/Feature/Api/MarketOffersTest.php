<?php

namespace Tests\Feature\Api;

use App\Http\Controllers\Api\App\OrderCouponController;
use App\Models\FamilyStorePlan;
use App\Models\MarketMessageSetting;
use App\Models\MarketOffer;
use App\Models\Order;
use App\Models\OrderCouponUsage;
use App\Models\OrderItem;
use App\Models\PartnerAccount;
use App\Models\PlatformRecord;
use App\Models\ProductiveFamily;
use App\Models\Store;
use App\Models\User;
use App\Services\Market\MarketOfferService;
use App\Services\OrderSettlementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MarketOffersTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private ProductiveFamily $family;

    private User $owner;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        FamilyStorePlan::query()->update(['commission_percent' => 20]);
        DB::table('app_settings')->updateOrInsert(['key' => 'settlements.family_commission_percentage'],
            ['value' => '20', 'created_at' => now(), 'updated_at' => now()]);
        $this->family = ProductiveFamily::create(['code' => 'MF1', 'owner_name' => 'Family', 'phone' => '0500000001', 'status' => 'active']);
        $this->store = Store::create(['productive_family_id' => $this->family->id, 'name_ar' => 'سفرة', 'slug' => 'market-offers', 'status' => 'active', 'is_open' => true]);
        $this->owner = User::factory()->create();
        $this->owner->forceFill(['is_platform_owner' => true])->save();
    }

    private function offers(): MarketOfferService
    {
        return app(MarketOfferService::class);
    }

    private function switchOn(): void
    {
        MarketMessageSetting::current()->update(['enabled' => true]);
        MarketOffer::query()->update(['is_active' => true]);
    }

    /** @param list<array{0: float, 1: int}> $lines price and quantity */
    private function order(array $lines, float $delivery = 20, string $phone = '0555555555'): Order
    {
        $subtotal = array_sum(array_map(fn (array $l): float => $l[0] * $l[1], $lines));
        $order = Order::create(['number' => 'MO-'.(++$this->seq), 'store_id' => $this->store->id, 'guest_session_id' => 'guest-'.$this->seq,
            'contact_phone' => $phone, 'status' => Order::STATUS_PENDING, 'payment_status' => Order::PAYMENT_UNPAID,
            'subtotal' => $subtotal, 'delivery_fee' => $delivery, 'discount' => 0, 'tax' => 0, 'total' => $subtotal + $delivery]);
        foreach ($lines as [$price, $quantity]) {
            OrderItem::create(['order_id' => $order->id, 'product_name' => 'صنف', 'quantity' => $quantity, 'unit_price' => $price, 'total' => $price * $quantity]);
        }

        return $order;
    }

    public function test_everything_is_installed_switched_off(): void
    {
        $this->assertFalse(MarketMessageSetting::current()->enabled);
        $this->assertSame(0, MarketOffer::query()->where('is_active', true)->count());
        $this->assertSame(0.0, $this->offers()->applyTo($this->order([[150, 1]])));
        $this->getJson('/api/v1/app/market-offers')->assertOk()->assertJsonPath('data.enabled', false)->assertJsonPath('data.offers', []);
    }

    public function test_free_delivery_covers_fifteen_and_the_customer_pays_the_rest(): void
    {
        $this->switchOn();
        $order = $this->order([[150, 1]], 20);
        $this->assertSame(15.0, $this->offers()->applyTo($order));
        $this->assertEquals(155, $order->fresh()->total);
        $this->assertEquals(15, $order->fresh()->discount);

        // Asking again never doubles it.
        $this->assertSame(0.0, $this->offers()->applyTo($order->fresh()));
        $this->assertEquals(155, $order->fresh()->total);

        // The delivery fee is not part of the 150.
        $this->assertSame(0.0, $this->offers()->applyTo($this->order([[140, 1]], 20)));
    }

    public function test_one_offer_per_order_and_it_is_the_better_one(): void
    {
        $this->switchOn();
        // Four pieces, cheapest is 10; delivery saves 15, so delivery wins.
        $order = $this->order([[60, 2], [30, 1], [10, 1]], 20);
        $this->assertSame(15.0, $this->offers()->applyTo($order));
        // Same basket next door: delivery 5, so the cheapest piece wins.
        $near = $this->order([[60, 2], [30, 1], [10, 1]], 5);
        $this->assertSame(10.0, $this->offers()->applyTo($near));
        $this->assertSame(1, OrderCouponUsage::query()->where('order_id', $near->id)->count());
        // The cheapest piece is capped, and three pieces are not enough.
        $this->assertSame(14.0, $this->offers()->applyTo($this->order([[32, 4]], 20)));
        $this->assertSame(0.0, $this->offers()->applyTo($this->order([[40, 3]], 20)));
    }

    public function test_the_offer_never_costs_more_than_zad_commission_and_the_family_is_paid_in_full(): void
    {
        $this->switchOn();
        $order = $this->order([[150, 1]], 20);
        DB::table('orders')->where('id', $order->id)->update(['family_commission_percent' => 5]);
        // 5% of 150 is 7.50, less the 1.50 gateway fee.
        $this->assertSame(6.0, $this->offers()->applyTo($order));

        $full = $this->order([[150, 1]], 20);
        $this->offers()->applyTo($full);
        $full->fresh()->update(['payment_status' => Order::PAYMENT_PAID, 'status' => Order::completedStatuses()[0], 'delivered_at' => now()]);
        $settlement = app(OrderSettlementService::class)->prepare($full->fresh());
        $this->assertEquals(120, $settlement->family_net);
        $this->assertEquals(20, $settlement->driver_net);
        $this->assertEquals(15, $settlement->platform_total);
    }

    public function test_paid_cancelled_and_partner_orders_are_left_alone(): void
    {
        $this->switchOn();
        $paid = $this->order([[150, 1]]);
        $paid->update(['payment_status' => Order::PAYMENT_PAID]);
        $this->assertSame(0.0, $this->offers()->applyTo($paid));
        $started = $this->order([[150, 1]]);
        DB::table('zad_payment_attempts')->insert(['order_id' => $started->id, 'gateway' => 'moyasar', 'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
            'amount_halalas' => 17000, 'currency' => 'SAR', 'status' => 'created', 'payload' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(0.0, $this->offers()->applyTo($started));

        PartnerAccount::unguarded(fn () => PartnerAccount::create(['productive_family_id' => $this->family->id, 'legal_name' => 'شريك', 'status' => 'active']));
        $this->assertSame(0.0, $this->offers()->applyTo($this->order([[150, 1]])));
    }

    public function test_a_limited_offer_stops_at_its_limit_and_unpaid_orders_give_their_place_back(): void
    {
        $this->switchOn();
        MarketOffer::query()->where('kind', 'cheapest')->delete();
        MarketOffer::query()->where('kind', 'delivery')->update(['max_orders' => 1]);
        $this->assertSame(15.0, $this->offers()->applyTo($first = $this->order([[150, 1]])));
        $this->assertSame(0.0, $this->offers()->applyTo($this->order([[150, 1]])));
        $this->travel(61)->minutes();
        $this->assertSame(15.0, $this->offers()->applyTo($this->order([[150, 1]])));
        $this->assertNotNull($first);
    }

    public function test_first_order_offer_is_for_new_customers_only(): void
    {
        $this->switchOn();
        MarketOffer::query()->delete();
        MarketOffer::create(['kind' => 'percent', 'title' => 'أول طلب', 'min_subtotal' => 60, 'percent' => 10, 'max_cost' => 10, 'first_order_only' => true, 'is_active' => true]);
        $first = $this->order([[60, 1]]);
        $this->assertSame(6.0, $this->offers()->applyTo($first));
        $first->fresh()->update(['payment_status' => Order::PAYMENT_PAID]);
        $this->assertSame(0.0, $this->offers()->applyTo($this->order([[60, 1]])));
        $this->assertSame(10.0, $this->offers()->applyTo($this->order([[200, 1]], 20, '0566666666')));
    }

    public function test_a_code_replaces_the_offer_only_when_it_saves_more(): void
    {
        $this->switchOn();
        foreach (['SMALL' => 5, 'BIG' => 20] as $code => $percent) {
            PlatformRecord::create(['resource' => 'coupons-offers', 'external_key' => $code, 'status' => 'active', 'payload' => ['code' => $code,
                'kind' => 'coupon', 'status' => 'active', 'discountType' => 'percentage', 'discountScope' => 'subtotal', 'value' => $percent,
                'zadSharePercent' => 100, 'familySharePercent' => 0, 'driverSharePercent' => 0]]);
        }
        $order = $this->order([[150, 1]], 20);
        $this->offers()->applyTo($order);
        $call = function (string $method, ?string $code) use ($order) {
            $request = Request::create('/', 'POST', $code ? ['coupon_code' => $code] : []);
            $request->headers->set('X-Guest-Session', $order->guest_session_id);

            return app(OrderCouponController::class)->{$method}($request, $order->fresh());
        };
        try {
            $call('apply', 'SMALL');
            $this->fail('The smaller code must not replace the offer.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString('أوفر', $e->getMessage());
        }
        $this->assertEquals(155, $order->fresh()->total);

        $call('apply', 'BIG');
        $this->assertEquals(140, $order->fresh()->total);
        $call('remove', null);
        $this->assertEquals(155, $order->fresh()->total);
    }

    public function test_ready_baskets_reach_the_offer_from_one_store(): void
    {
        $this->switchOn();
        $delivery = MarketOffer::query()->where('kind', 'delivery')->firstOrFail();
        $url = "/api/v1/app/market-offers/{$delivery->id}/baskets";
        $this->getJson($url)->assertOk()->assertJsonPath('data', []);

        $category = DB::table('categories')->insertGetId(['name_ar' => 'أكل', 'name_en' => 'Food', 'slug' => 'food-mo', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([65, 45, 32, 25, 14] as $i => $price) {
            \App\Models\Product::create(['store_id' => $this->store->id, 'category_id' => $category, 'sku' => 'MO'.$i, 'name_ar' => 'صنف '.$price,
                'price' => $price, 'status' => 'active', 'is_available' => true]);
        }
        $baskets = $this->getJson($url)->assertOk()->json('data');
        $this->assertCount(1, $baskets);
        $this->assertGreaterThanOrEqual(150, $baskets[0]['total']);
        $this->assertEquals($baskets[0]['total'], array_sum(array_map(fn ($i) => $i['price'] * $i['quantity'], $baskets[0]['items'])));

        // 110 already in the cart: only what is missing, from the same store.
        $gap = $this->getJson("$url?store_id={$this->store->id}&have=110&pieces=2")->assertOk()->json('data');
        $this->assertNotEmpty($gap);
        foreach ($gap as $b) {
            $this->assertGreaterThanOrEqual(40, $b['total']);
            $this->assertLessThanOrEqual(80, $b['total']);
        }
        MarketMessageSetting::current()->update(['enabled' => false]);
        $this->getJson($url)->assertNotFound();
    }

    public function test_owner_controls_everything_and_a_losing_offer_cannot_be_switched_on(): void
    {
        $this->getJson('/api/admin/market-offers')->assertUnauthorized();
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/admin/market-offers')->assertForbidden();

        Sanctum::actingAs($this->owner);
        $list = $this->getJson('/api/admin/market-offers')->assertOk();
        $this->assertEquals(13.5, $list->json('data.offers.0.lowest_profit'));

        $losing = ['kind' => 'cheapest', 'title' => 'الرابع مجاني', 'min_subtotal' => 128, 'min_items' => 4, 'max_cost' => 32, 'is_active' => true];
        $this->postJson('/api/admin/market-offers', $losing)->assertUnprocessable()->assertJsonValidationErrors('min_subtotal');
        $id = $this->postJson('/api/admin/market-offers', ['max_cost' => 14] + $losing)->assertCreated()->json('data.id');
        $this->patchJson("/api/admin/market-offers/$id", ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);
        $this->patchJson("/api/admin/market-offers/$id", ['max_cost' => 32])->assertOk();
        $this->patchJson("/api/admin/market-offers/$id", ['is_active' => true])->assertUnprocessable();
        $this->deleteJson("/api/admin/market-offers/$id")->assertOk();

        $this->patchJson('/api/admin/market-offers/settings', ['every_seconds' => 5])->assertUnprocessable();
        $this->patchJson('/api/admin/market-offers/settings', ['enabled' => true, 'every_seconds' => 30, 'pages' => ['home', 'cart']])->assertOk();
        MarketOffer::query()->update(['is_active' => true]);
        $this->getJson('/api/v1/app/market-offers')->assertOk()->assertJsonPath('data.enabled', true)->assertJsonPath('data.pages', ['home', 'cart'])
            ->assertJsonCount(2, 'data.offers')->assertJsonMissingPath('data.offers.0.lowest_profit');
    }

    public function test_suggestions_are_never_losing_and_say_when_there_is_no_data(): void
    {
        Sanctum::actingAs($this->owner);
        foreach ([20, 8] as $rate) {
            FamilyStorePlan::query()->update(['commission_percent' => $rate]);
            $got = $this->getJson('/api/admin/market-offers/suggestions?count=8&day=4')->assertOk()->json('data');
            $this->assertStringContainsString('ما فيه طلبات', $got['note']);
            $this->assertNotEmpty($got['suggestions']);
            foreach ($got['suggestions'] as $s) {
                $this->assertStringNotContainsString('{min}', $s['title'].$s['subtitle'].$s['details']);
                $this->assertTrue($s['lowest_profit'] === null || $s['lowest_profit'] >= 0, $s['key']);
                $this->postJson('/api/admin/market-offers', array_diff_key($s, array_flip(['key', 'reason', 'topics', 'lowest_profit'])) + ['is_active' => true])->assertCreated();
                MarketOffer::query()->latest('id')->first()->forceDelete();
            }
        }
        $order = $this->order([[70, 2]]);
        $order->update(['payment_status' => Order::PAYMENT_PAID]);
        $this->assertStringContainsString('1 طلب', $this->getJson('/api/admin/market-offers/suggestions')->assertOk()->json('data.note'));
        $this->assertSame(1, count($this->getJson('/api/admin/market-offers/suggestions?count=1&topic=free')->json('data.suggestions')));
    }
}
