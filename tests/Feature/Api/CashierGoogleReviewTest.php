<?php

namespace Tests\Feature\Api;

use App\Models\AppProfile;
use App\Models\CashierSelfOrder;
use App\Models\FamilyCashierGrant;
use App\Models\FamilyStoreGrant;
use App\Models\PartnerAccount;
use App\Models\Product;
use App\Models\ProductiveFamily;
use App\Models\Store;
use App\Models\User;
use App\Services\App\CashierReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CashierGoogleReviewTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/app/family/cashier';
    private const LINK = 'https://g.page/r/CdXyZ123abc/review';

    private ProductiveFamily $family;
    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->family = ProductiveFamily::query()->create([
            'code' => 'PF-GRV1', 'owner_name' => 'أسرة التقييم', 'phone' => '0551118888', 'status' => 'approved',
        ]);
        $this->store = Store::query()->create([
            'productive_family_id' => $this->family->id, 'name_ar' => 'سوبو', 'slug' => 'grv-store', 'status' => 'active', 'is_open' => true,
        ]);
        $owner = User::factory()->create();
        AppProfile::query()->create([
            'user_id' => $owner->id, 'productive_family_id' => $this->family->id,
            'roles' => ['productive_family'], 'active_mode' => 'productive_family',
        ]);
        FamilyStoreGrant::query()->create(['productive_family_id' => $this->family->id, 'plan_code' => 'gold', 'source' => 'owner_grant',
            'starts_at' => now()->subMinute(), 'ends_at' => now()->addDays(10)]);
        FamilyCashierGrant::query()->create(['productive_family_id' => $this->family->id, 'source' => 'owner_grant',
            'starts_at' => now()->subMinute(), 'ends_at' => now()->addDays(5)]);
        Sanctum::actingAs($owner);
    }

    /** @return array{0: int, 1: string} the receipt and its public token */
    private function order(): array
    {
        $p = Product::query()->forceCreate(['store_id' => $this->store->id, 'name_ar' => 'الكبسة المطورة', 'price' => 25, 'status' => 'active',
            'is_available' => true, 'preparation_minutes' => 10, 'package_size' => 'small']);
        $r = $this->postJson(self::API.'/sales', ['items' => [['product_id' => $p->id, 'quantity' => 1]],
            'payment_method' => 'cash', 'channel' => 'shop', 'order_pager' => true])->assertCreated();

        return [(int) $r->json('data.order.id'), basename(parse_url($r->json('data.order.order_url'), PHP_URL_PATH))];
    }

    public function test_only_google_map_links_are_accepted(): void
    {
        foreach ([self::LINK, 'g.page/r/CdXyZ123abc/review', 'https://maps.app.goo.gl/AbCd12', 'https://search.google.com/local/writereview?placeid=ChIJ1',
            'https://www.google.com/maps/place/Sobo', 'https://maps.google.com/?cid=123'] as $good) {
            $this->assertNotNull(CashierReviewService::cleanUrl($good), $good);
        }
        foreach (['', 'http://g.page/r/x/review', 'https://google.com.evil.sa/maps/x', 'https://www.google.com/url?q=https://evil.sa', 'https://evil.sa/g.page/r/x',
            'javascript:alert(1)', 'https://g.page@evil.sa/r/x', 'https://g.page/', 'https://g.page/r/x"><script>'] as $bad) {
            $this->assertNull(CashierReviewService::cleanUrl($bad), $bad);
        }
    }

    public function test_the_owner_saves_the_link_and_the_customer_is_asked_after_collecting(): void
    {
        [$id, $token] = $this->order();
        // No link yet: the customer's page is exactly as before.
        $this->get('/o/'.$token)->assertOk()->assertDontSee('id="rvw"', false);
        $this->postJson('/api/v1/order-review/'.$token, ['stars' => 5])->assertNotFound();

        $this->getJson(self::API.'/google-reviews')->assertOk()->assertJsonPath('data.url', null)->assertJsonPath('data.count', 0);
        $this->putJson(self::API.'/google-reviews', ['url' => 'https://evil.sa/x'])->assertUnprocessable();
        $this->putJson(self::API.'/google-reviews', ['url' => self::LINK])->assertOk()->assertJsonPath('data.url', self::LINK);

        $this->get('/o/'.$token)->assertOk()->assertSee('id="rvw"', false)->assertSee(self::LINK, false)->assertSee('قيّمنا في قوقل ماب')->assertSee('سوبو');

        // Not before the order is ready.
        $this->postJson('/api/v1/order-review/'.$token, ['stars' => 5])->assertUnprocessable();
        $this->patchJson(self::API.'/orders/'.$id, ['status' => 'ready'])->assertOk();
        $this->patchJson(self::API.'/orders/'.$id, ['status' => 'collected'])->assertOk();
        $this->postJson('/api/v1/order-review/'.$token, ['stars' => 6])->assertUnprocessable();
        $this->postJson('/api/v1/order-review/'.$token, [])->assertUnprocessable();
        $this->postJson('/api/v1/order-review/'.$token, ['stars' => 2])->assertOk();
        // Google opens for a two-star customer just the same, and a changed mind is one rating, not two.
        $this->postJson('/api/v1/order-review/'.$token, ['google' => true])->assertOk();
        $this->postJson('/api/v1/order-review/'.$token, ['stars' => 4])->assertOk();
        $this->assertSame(1, DB::table('cashier_order_reviews')->count());
        $this->getJson(self::API.'/google-reviews')->assertOk()->assertJsonPath('data.count', 1)->assertJsonPath('data.google_opened', 1)
            ->assertJsonPath('data.latest.0.stars', 4);

        // Turned off: the page goes back to what it was, and the ratings stay.
        $this->putJson(self::API.'/google-reviews', ['url' => null])->assertOk()->assertJsonPath('data.url', null)->assertJsonPath('data.count', 1);
        $this->get('/o/'.$token)->assertOk()->assertDontSee('id="rvw"', false);
    }

    public function test_the_counter_page_and_a_self_order_ask_too(): void
    {
        $this->putJson(self::API.'/google-reviews', ['url' => self::LINK])->assertOk();
        $station = $this->getJson(self::API.'/mirror/stations')->assertOk()->json('data.stations.0.id');
        $kToken = DB::table('cashier_mirror_stations')->where('id', $station)->value('token');
        $this->get('/k/'.$kToken)->assertOk()->assertSee('id="rvw"', false)->assertSee(self::LINK, false);

        $this->putJson(self::API.'/self-orders/settings', ['enabled' => true])->assertOk();
        $order = CashierSelfOrder::query()->forceCreate(['store_id' => $this->store->id, 'public_token' => str_repeat('b', 40), 'number' => 7,
            'status' => 'paid', 'items' => [['name' => 'لاتيه', 'quantity' => 1, 'unit_price' => 14]], 'total' => 14, 'ready_at' => now()]);
        $this->postJson('/api/v1/order-review/'.$order->public_token, ['stars' => 5])->assertOk();
        $this->getJson(self::API.'/google-reviews')->assertJsonPath('data.latest.0.order_no', 7);
    }

    public function test_a_partner_shop_is_left_as_it_is(): void
    {
        [, $token] = $this->order();
        $this->store->forceFill(['google_review_url' => self::LINK])->save();
        PartnerAccount::query()->create(['productive_family_id' => $this->family->id, 'legal_name' => 'بيت سوبو', 'status' => 'active', 'zad_commission_rate' => 5]);
        $this->getJson(self::API.'/google-reviews')->assertForbidden();
        $this->get('/o/'.$token)->assertOk()->assertDontSee('id="rvw"', false);
    }
}
