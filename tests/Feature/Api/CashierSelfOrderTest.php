<?php

namespace Tests\Feature\Api;

use App\Models\AppProfile;
use App\Models\FamilyCashierGrant;
use App\Models\FamilyStoreGrant;
use App\Models\Product;
use App\Models\ProductiveFamily;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CashierSelfOrderTest extends TestCase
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
            'code' => 'PF-SELF1', 'owner_name' => 'أسرة الخدمة الذاتية', 'phone' => '0551118888', 'status' => 'approved',
        ]);
        $this->store = Store::query()->create([
            'productive_family_id' => $this->family->id, 'name_ar' => 'قهوة الحي', 'slug' => 'self-store', 'status' => 'active', 'is_open' => true,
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

    public function test_owner_picks_one_of_ten_looks_and_previews_it_signed_even_while_off(): void
    {
        $this->product('لاتيه', 14);
        $token = $this->token();

        // Saving a look (and a gold-store colour) shows it to customers.
        $this->putJson(self::API.'/self-orders/settings', ['look' => 'heart_flip', 'theme' => 'gold_black'])->assertOk()
            ->assertJsonPath('data.look', 'heart_flip')->assertJsonPath('data.theme', 'gold_black');
        $this->get('/s/'.$token)->assertOk()->assertSee('"heart_flip"', false)->assertSee('#D4A64A', false)
            ->assertHeader('X-Frame-Options', 'DENY');
        $this->putJson(self::API.'/self-orders/settings', ['look' => 'spiral'])->assertUnprocessable();

        // Every look renders with the shop's products.
        foreach (\App\Services\App\CashierSelfOrderService::LOOKS as $look) {
            $this->putJson(self::API.'/self-orders/settings', ['look' => $look])->assertOk();
            $this->get('/s/'.$token)->assertOk()->assertSee('لاتيه');
        }

        // The owner's preview link: any look/colour, framed inside Zad Sync only, works while self-order is off.
        $preview = $this->getJson(self::API.'/self-orders')->json('data.preview_url');
        $this->assertStringContainsString('?pv=', $preview);
        $this->putJson(self::API.'/self-orders/settings', ['enabled' => false])->assertOk();
        $this->get('/s/'.$token)->assertNotFound();
        $path = parse_url($preview, PHP_URL_PATH).'?'.parse_url($preview, PHP_URL_QUERY);
        $page = $this->get($path.'&look=radial_dial&theme=sea_mint')->assertOk()
            ->assertSee('"radial_dial"', false)->assertSee('#0F8F87', false)->assertSee('معاينة من الكاشير');
        $this->assertNull($page->headers->get('X-Frame-Options'));
        $this->assertStringContainsString('frame-ancestors', (string) $page->headers->get('Content-Security-Policy'));
        $this->get('/s/'.$token.'?pv=wrongsignature0000000000')->assertNotFound();
    }

    private function product(string $name, float $price, bool $available = true): Product
    {
        return Product::query()->forceCreate([
            'store_id' => $this->store->id, 'name_ar' => $name, 'price' => $price, 'status' => 'active',
            'is_available' => $available, 'preparation_minutes' => 5, 'package_size' => 'small',
        ]);
    }

    private function token(): string
    {
        $url = $this->getJson(self::API.'/self-orders')->assertOk()->json('data.url');
        $this->assertNotNull($url);

        return basename(parse_url($url, PHP_URL_PATH));
    }

    public function test_customer_orders_from_the_qr_and_the_cashier_rings_it_up(): void
    {
        $latte = $this->product('لاتيه', 14);
        $cake = $this->product('كيكة', 9.5);
        $token = $this->token();

        $this->get('/s/'.$token)->assertOk()->assertSee('قهوة الحي')->assertSee('لاتيه')->assertSee('كيكة');

        // The phone sends a lower price; the server ignores it and uses the product's.
        $r = $this->postJson('/api/v1/self-order/'.$token.'/orders', [
            'items' => [['product_id' => $latte->id, 'quantity' => 2, 'unit_price' => 1], ['product_id' => $cake->id, 'quantity' => 1]],
            'customer_name' => 'فهد',
        ])->assertCreated();
        $this->assertSame(1, $r->json('data.number'));
        $this->assertEquals(37.5, $r->json('data.total'));
        $page = parse_url($r->json('data.url'), PHP_URL_PATH);
        $this->get($page)->assertOk()->assertSee('رقم طلبك');

        $live = $this->getJson(self::API.'/self-orders')->assertOk();
        $this->assertCount(1, $live->json('data.orders'));
        $id = $live->json('data.orders.0.id');
        $this->assertSame('فهد', $live->json('data.orders.0.customer_name'));

        $this->patchJson(self::API.'/self-orders/'.$id, ['status' => 'taken'])->assertOk();
        $sale = $this->postJson(self::API.'/sales', ['items' => [['product_id' => $latte->id, 'quantity' => 2], ['product_id' => $cake->id, 'quantity' => 1]],
            'payment_method' => 'cash', 'channel' => 'shop'])->assertCreated();
        // Paid orders stay on the counter until handed over, so "ready" can still ring.
        $this->patchJson(self::API.'/self-orders/'.$id, ['status' => 'paid', 'sale_receipt_id' => $sale->json('data.id')])->assertOk()
            ->assertJsonCount(1, 'data.orders')->assertJsonPath('data.orders.0.paid', true);

        $status = str_replace('/s/'.$token.'/o/', '/api/v1/self-order/'.$token.'/orders/', $page).'/status';
        $this->getJson($status)->assertOk()->assertJsonPath('data.status', 'paid');

        // Next order of the day gets the next number.
        $second = $this->postJson('/api/v1/self-order/'.$token.'/orders', ['items' => [['product_id' => $cake->id, 'quantity' => 1]]])->assertCreated();
        $this->assertSame(2, $second->json('data.number'));
    }

    public function test_other_stores_products_and_unavailable_items_are_refused(): void
    {
        $this->product('لاتيه', 14);
        $off = $this->product('موقوف', 5, false);
        $otherFamily = ProductiveFamily::query()->create(['code' => 'PF-SELF2', 'owner_name' => 'ثانية', 'phone' => '0551119999', 'status' => 'approved']);
        $otherStore = Store::query()->create(['productive_family_id' => $otherFamily->id, 'name_ar' => 'ثاني', 'slug' => 'other-self', 'status' => 'active', 'is_open' => true]);
        $foreign = Product::query()->forceCreate(['store_id' => $otherStore->id, 'name_ar' => 'غريب', 'price' => 1, 'status' => 'active', 'is_available' => true, 'preparation_minutes' => 1, 'package_size' => 'small']);
        $token = $this->token();

        $this->postJson('/api/v1/self-order/'.$token.'/orders', ['items' => [['product_id' => $foreign->id, 'quantity' => 1]]])->assertUnprocessable();
        $this->postJson('/api/v1/self-order/'.$token.'/orders', ['items' => [['product_id' => $off->id, 'quantity' => 1]]])->assertUnprocessable();
        $this->get('/s/'.$token)->assertOk()->assertDontSee('موقوف');
    }

    public function test_one_phone_cannot_flood_the_counter_and_bad_tokens_are_not_found(): void
    {
        $latte = $this->product('لاتيه', 14);
        $token = $this->token();
        foreach (range(1, 3) as $n) {
            $this->postJson('/api/v1/self-order/'.$token.'/orders', ['items' => [['product_id' => $latte->id, 'quantity' => 1]]])->assertCreated();
        }
        $this->postJson('/api/v1/self-order/'.$token.'/orders', ['items' => [['product_id' => $latte->id, 'quantity' => 1]]])->assertUnprocessable();

        $this->get('/s/AAAAAAAAAAAAAAAAAAAAAAAA')->assertNotFound();
    }

    public function test_owner_can_turn_it_off_and_the_menu_screen_shows_the_qr(): void
    {
        $this->product('لاتيه', 14);
        $token = $this->token();
        $this->putJson(self::API.'/self-orders/settings', ['enabled' => false])->assertOk()->assertJsonPath('data.enabled', false);
        $this->get('/s/'.$token)->assertNotFound();
        $this->putJson(self::API.'/self-orders/settings', ['enabled' => true])->assertOk();
        $feed = app(\App\Services\App\CashierScreenService::class)->feed($this->store->fresh());
        $this->assertStringContainsString('/s/'.$token, $feed['self_order']['url']);
    }

    public function test_owner_picks_the_menu_colour_and_customers_see_it(): void
    {
        $this->product('لاتيه', 14);
        $token = $this->token();

        $this->get('/s/'.$token)->assertOk()->assertSee('#C49A3C', false)->assertSee('لاتيه');
        $this->putJson(self::API.'/self-orders/settings', ['theme' => 'teal'])->assertOk()
            ->assertJsonPath('data.theme', 'teal')->assertJsonPath('data.enabled', true);
        $this->get('/s/'.$token)->assertOk()->assertSee('#0FA3A3', false);
        $this->putJson(self::API.'/self-orders/settings', ['theme' => 'purple'])->assertUnprocessable();
        $this->putJson(self::API.'/self-orders/settings', [])->assertUnprocessable();
    }

    public function test_counter_gives_a_time_then_ready_rings_the_customer_page(): void
    {
        $latte = $this->product('لاتيه', 14);
        $token = $this->token();
        $r = $this->postJson('/api/v1/self-order/'.$token.'/orders', [
            'items' => [['product_id' => $latte->id, 'quantity' => 1]], 'customer_phone' => '0551234567', 'phone_consent' => true,
        ])->assertCreated();
        $status = str_replace('/s/'.$token.'/o/', '/api/v1/self-order/'.$token.'/orders/', parse_url($r->json('data.url'), PHP_URL_PATH)).'/status';
        $id = $this->getJson(self::API.'/self-orders')->json('data.orders.0.id');

        $this->patchJson(self::API.'/self-orders/'.$id, ['eta_minutes' => 3])->assertOk()
            ->assertJsonPath('data.orders.0.eta_minutes', 3)->assertJsonPath('data.orders.0.ready', false);
        $this->assertNotNull($this->getJson($status)->json('data.eta_at'));
        $this->assertFalse($this->getJson($status)->json('data.ready'));

        $this->patchJson(self::API.'/self-orders/'.$id, ['action' => 'ready'])->assertOk()
            ->assertJsonPath('data.orders.0.ready', true)->assertJsonPath('data.orders.0.customer_phone', '0551234567');
        $this->getJson($status)->assertJsonPath('data.ready', true);

        $this->patchJson(self::API.'/self-orders/'.$id, ['action' => 'collected'])->assertOk();
        $this->getJson($status)->assertJsonPath('data.collected', true)->assertJsonPath('data.ready', false);
        $this->patchJson(self::API.'/self-orders/'.$id, ['eta_minutes' => 0])->assertUnprocessable();
    }

    public function test_a_phone_without_the_customers_consent_is_not_kept(): void
    {
        $latte = $this->product('لاتيه', 14);
        $token = $this->token();
        $this->postJson('/api/v1/self-order/'.$token.'/orders', [
            'items' => [['product_id' => $latte->id, 'quantity' => 1]], 'customer_phone' => '0551234567',
        ])->assertCreated();
        $this->getJson(self::API.'/self-orders')->assertOk()->assertJsonPath('data.orders.0.customer_phone', null);
    }

    public function test_the_menu_speaks_the_visitors_languages(): void
    {
        $latte = $this->product('لاتيه', 14);
        $latte->forceFill(['name_en' => 'Latte'])->save();
        $token = $this->token();
        $this->get('/s/'.$token)->assertOk()->assertSee('أرسل الطلب للكاشير')->assertSee('dir="rtl"', false);
        $this->get('/s/'.$token.'?lang=en')->assertOk()->assertSee('Send the order to the counter')->assertSee('Latte')->assertSee('dir="ltr"', false);
        $this->get('/s/'.$token.'?lang=ur')->assertOk()->assertSee('آرڈر کاؤنٹر کو بھیجیں')->assertSee('dir="rtl"', false);
        $this->get('/s/'.$token.'?lang=xx')->assertOk()->assertSee('أرسل الطلب للكاشير');
    }
}
