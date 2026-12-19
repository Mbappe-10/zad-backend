<?php

namespace Tests\Feature\Api;

use App\Models\AppProfile;
use App\Models\CashierMaterial;
use App\Models\CashierRecipeItem;
use App\Models\CashierStaff;
use App\Models\FamilyCashierGrant;
use App\Models\FamilyStoreGrant;
use App\Models\Product;
use App\Models\ProductiveFamily;
use App\Models\Store;
use App\Models\User;
use App\Services\App\CashierGrowthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CashierPagerTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/app/family/cashier';

    private ProductiveFamily $family;
    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        $plan = \App\Models\FamilyStorePlan::query()->where('code', 'cashier_pro')->first();
        $plan?->update(['capabilities' => array_replace((array) $plan->capabilities, ['trial_enabled' => false])]);
        $this->family = ProductiveFamily::query()->create([
            'code' => 'PF-PGR1', 'owner_name' => 'أسرة الولاء', 'phone' => '0551117777', 'status' => 'approved',
        ]);
        $this->store = Store::query()->create([
            'productive_family_id' => $this->family->id, 'name_ar' => 'سوبو', 'slug' => 'pgr-store', 'status' => 'active', 'is_open' => true,
        ]);
        $owner = User::factory()->create();
        AppProfile::query()->create([
            'user_id' => $owner->id, 'productive_family_id' => $this->family->id,
            'roles' => ['productive_family'], 'active_mode' => 'productive_family',
        ]);
        FamilyStoreGrant::query()->create([
            'productive_family_id' => $this->family->id, 'plan_code' => 'gold', 'source' => 'owner_grant',
            'starts_at' => now()->subMinute(), 'ends_at' => now()->addDays(10),
        ]);
        FamilyCashierGrant::query()->create(['productive_family_id' => $this->family->id, 'source' => 'owner_grant',
            'starts_at' => now()->subMinute(), 'ends_at' => now()->addDays(5)]);
        Sanctum::actingAs($owner);
    }

    private function product(string $name, float $price): Product
    {
        return Product::query()->forceCreate([
            'store_id' => $this->store->id, 'name_ar' => $name, 'price' => $price, 'status' => 'active',
            'is_available' => true, 'preparation_minutes' => 10, 'package_size' => 'small',
        ]);
    }

    private function sell(Product $p, int $qty, string $phone, bool $redeem = false)
    {
        return $this->postJson(self::API.'/sales', ['items' => [['product_id' => $p->id, 'quantity' => $qty]],
            'payment_method' => 'cash', 'channel' => 'shop', 'customer_phone' => $phone] + ($redeem ? ['loyalty_redeem' => true] : []));
    }

    public function test_a_counter_order_gets_a_number_and_the_customer_page_turns_ready(): void
    {
        $coffee = $this->product('لاتيه', 14);
        $r = $this->postJson(self::API.'/sales', ['items' => [['product_id' => $coffee->id, 'quantity' => 1]],
            'payment_method' => 'cash', 'channel' => 'shop', 'order_pager' => true, 'order_eta_minutes' => 7])->assertCreated();
        $this->assertSame(1, $r->json('data.order.order_no'));
        $this->assertSame('preparing', $r->json('data.order.status'));
        $second = $this->postJson(self::API.'/sales', ['items' => [['product_id' => $coffee->id, 'quantity' => 2]],
            'payment_method' => 'cash', 'channel' => 'shop', 'order_pager' => true])->assertCreated();
        $this->assertSame(2, $second->json('data.order.order_no'));

        $token = basename(parse_url($r->json('data.order.order_url'), PHP_URL_PATH));
        $this->get('/o/'.$token)->assertOk()->assertSee('رقم طلبك')->assertSee('يتجهّز الحين');
        $this->getJson('/o/'.$token.'/status')->assertOk()->assertJsonPath('data.status', 'preparing');

        $this->getJson(self::API.'/orders')->assertOk()->assertJsonCount(2, 'data.preparing');
        $this->patchJson(self::API.'/orders/'.$r->json('data.id'), ['status' => 'ready'])->assertOk()
            ->assertJsonCount(1, 'data.ready')->assertJsonCount(1, 'data.preparing');
        $this->getJson('/o/'.$token.'/status')->assertJsonPath('data.status', 'ready');
        $this->patchJson(self::API.'/orders/'.$r->json('data.id'), ['status' => 'collected'])->assertOk()->assertJsonCount(0, 'data.ready');

        // A plain sale has no order page.
        $plain = $this->postJson(self::API.'/sales', ['items' => [['product_id' => $coffee->id, 'quantity' => 1]],
            'payment_method' => 'cash', 'channel' => 'shop'])->assertCreated();
        $this->assertNull($plain->json('data.order'));
        $this->get('/o/'.basename(parse_url($plain->json('data.url'), PHP_URL_PATH)))->assertNotFound();
    }

    public function test_the_owner_picks_the_pager_ring_and_the_customer_page_plays_it(): void
    {
        $this->getJson(self::API.'/pager/tone')->assertOk()
            ->assertJsonPath('data.tone', 'classic')->assertJsonCount(9, 'data.tones');
        $this->putJson(self::API.'/pager/tone', ['tone' => 'nope'])->assertUnprocessable();
        $this->putJson(self::API.'/pager/tone', ['tone' => 'loud_alarm'])->assertOk()->assertJsonPath('data.tone', 'loud_alarm');
        $this->assertSame('loud_alarm', $this->store->refresh()->pager_tone);

        $coffee = $this->product('موكا', 15);
        $r = $this->postJson(self::API.'/sales', ['items' => [['product_id' => $coffee->id, 'quantity' => 1]],
            'payment_method' => 'cash', 'channel' => 'shop', 'order_pager' => true])->assertCreated();
        $token = basename(parse_url($r->json('data.order.order_url'), PHP_URL_PATH));
        $this->get('/o/'.$token)->assertOk()->assertSee('"loud_alarm"', false)->assertSee('ZadAlarm', false)->assertSee('وقّف الرنة');

        // The listening page: every ring, framable inside the app.
        $page = $this->get('/pager/tones?t=loud_alarm')->assertOk()->assertSee('جرس الكاونتر')->assertSee('جرس عالي')->assertSee('المختارة الحين');
        $this->assertStringContainsString('frame-ancestors', (string) $page->headers->get('Content-Security-Policy'));
        $this->assertFalse($page->headers->has('X-Zad-Preview-Frame'));
    }

    public function test_the_counter_sees_the_customer_phone_for_whatsapp_but_the_order_page_does_not(): void
    {
        $coffee = $this->product('موكا', 12);
        $r = $this->postJson(self::API.'/sales', ['items' => [['product_id' => $coffee->id, 'quantity' => 1]],
            'payment_method' => 'cash', 'channel' => 'shop', 'order_pager' => true, 'order_eta_minutes' => 2,
            'customer_phone' => '0551234567'])->assertCreated();

        $board = $this->getJson(self::API.'/orders')->assertOk();
        $this->assertNotEmpty($board->json('data.preparing.0.customer_phone'));
        $this->patchJson(self::API.'/orders/'.$r->json('data.id'), ['status' => 'ready'])->assertOk()
            ->assertJsonPath('data.ready.0.order_no', $r->json('data.order.order_no'));

        $token = basename(parse_url($r->json('data.order.order_url'), PHP_URL_PATH));
        $status = $this->getJson('/o/'.$token.'/status')->assertOk();
        $this->assertStringNotContainsString('551234567', $status->getContent());
    }

    public function test_the_loyalty_card_shows_stamps_and_scanning_it_adds_the_next_one(): void
    {
        $coffee = $this->product('لاتيه', 14);
        $this->putJson(self::API.'/loyalty', ['active' => true, 'mode' => 'stamps', 'stamps_required' => 5, 'stamp_reward_value' => 14])->assertOk();
        $first = $this->postJson(self::API.'/sales', ['items' => [['product_id' => $coffee->id, 'quantity' => 1]],
            'payment_method' => 'cash', 'channel' => 'shop', 'customer_phone' => '0551234567'])->assertCreated();
        $cardUrl = $first->json('data.loyalty.card_url');
        $this->assertNotNull($cardUrl);
        $this->assertStringContainsString($cardUrl, $first->json('data.whatsapp.text'));
        $token = basename(parse_url($cardUrl, PHP_URL_PATH));
        $this->get('/l/'.$token)->assertOk()->assertSee('سوبو')->assertSee('1 / 5');

        $this->getJson(self::API.'/loyalty/lookup?card='.urlencode($cardUrl))->assertOk()
            ->assertJsonPath('data.member.stamps', 1)->assertJsonPath('data.phone', '966551234567');
        // Next visit: the cashier scans the card QR instead of typing the number.
        $this->postJson(self::API.'/sales', ['items' => [['product_id' => $coffee->id, 'quantity' => 1]],
            'payment_method' => 'cash', 'channel' => 'shop', 'loyalty_card' => $cardUrl])->assertCreated()
            ->assertJsonPath('data.loyalty.stamps', 2);
        $this->get('/l/'.$token)->assertSee('2 / 5');
    }

    public function test_a_customer_joins_from_the_counter_qr(): void
    {
        $this->putJson(self::API.'/loyalty', ['active' => true, 'mode' => 'stamps', 'stamps_required' => 6, 'stamp_reward_value' => 10])->assertOk();
        $join = $this->putJson(self::API.'/loyalty/card', ['card_color' => '#0b1b3a'])->assertOk()
            ->assertJsonPath('data.card_color', '#0B1B3A')->json('data.join_url');
        $path = parse_url($join, PHP_URL_PATH);
        $this->get($path)->assertOk()->assertSee('بطاقة ولاء سوبو');
        // Without the customer's consent the number is not kept.
        $this->post($path, ['phone' => '0559876543', 'name' => 'نورة'])->assertSessionHasErrors('consent');
        $this->assertDatabaseMissing('cashier_loyalty_members', ['store_id' => $this->store->id, 'phone' => '966559876543']);
        $this->post($path, ['phone' => '0559876543', 'name' => 'نورة', 'consent' => '1'])->assertRedirect();
        $this->assertDatabaseHas('cashier_loyalty_members', ['store_id' => $this->store->id, 'phone' => '966559876543']);
        // Joining again with the same number does not reveal the card.
        $this->post($path, ['phone' => '0559876543', 'consent' => '1'])->assertOk()->assertSee('مسجّل عندنا من قبل');
        $this->post($path, ['phone' => '123', 'consent' => '1'])->assertOk()->assertSee('رقم جوال سعودي');
    }

    public function test_a_crowd_on_one_wifi_keeps_getting_its_order_status(): void
    {
        $coffee = $this->product('لاتيه', 14);
        $tokens = [];
        for ($i = 0; $i < 12; $i++) {
            $r = $this->postJson(self::API.'/sales', ['items' => [['product_id' => $coffee->id, 'quantity' => 1]],
                'payment_method' => 'cash', 'channel' => 'shop', 'order_pager' => true])->assertCreated();
            $tokens[] = basename(parse_url($r->json('data.order.order_url'), PHP_URL_PATH));
        }
        // Twelve phones, each asking 10 times (15 seconds at 1.5 s), all from the same address.
        for ($round = 0; $round < 10; $round++) {
            foreach ($tokens as $t) {
                $this->getJson('/o/'.$t.'/status')->assertOk();
            }
        }
    }
}
