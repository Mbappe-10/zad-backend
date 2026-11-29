<?php

namespace Tests\Feature\Api;

use App\Models\AppProfile;
use App\Models\Category;
use App\Models\FamilyCashierGrant;
use App\Models\FamilyStoreGrant;
use App\Models\Product;
use App\Models\ProductiveFamily;
use App\Models\Store;
use App\Models\User;
use App\Services\App\CashierScreenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Menu screens: per-screen playlist, QR choice, wall categories, dayparts, best sellers, ready numbers. */
class CashierScreensProTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/app/family/cashier';

    private Store $store;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $plan = \App\Models\FamilyStorePlan::query()->where('code', 'cashier_pro')->first();
        $plan?->update(['capabilities' => array_replace((array) $plan->capabilities, ['trial_enabled' => false])]);
        $family = ProductiveFamily::query()->create(['code' => 'PF-WALL1', 'owner_name' => 'محل الجدار', 'phone' => '0551112222', 'status' => 'approved']);
        $this->store = Store::query()->create(['productive_family_id' => $family->id, 'name_ar' => 'برجر الحي', 'slug' => 'wall-store', 'status' => 'active', 'is_open' => true]);
        $this->owner = User::factory()->create();
        AppProfile::query()->create(['user_id' => $this->owner->id, 'productive_family_id' => $family->id, 'roles' => ['productive_family'], 'active_mode' => 'productive_family']);
        FamilyStoreGrant::query()->create(['productive_family_id' => $family->id, 'plan_code' => 'gold', 'source' => 'owner_grant', 'starts_at' => now()->subMinute(), 'ends_at' => now()->addDays(30)]);
        FamilyCashierGrant::query()->create(['productive_family_id' => $family->id, 'source' => 'owner_grant', 'starts_at' => now()->subMinute(), 'ends_at' => now()->addDays(30)]);
        Sanctum::actingAs($this->owner);
    }

    private function product(string $name, float $price, ?int $category = null): Product
    {
        return Product::query()->forceCreate(['store_id' => $this->store->id, 'category_id' => $category, 'name_ar' => $name, 'price' => $price,
            'status' => 'active', 'is_available' => true, 'preparation_minutes' => 5, 'package_size' => 'small']);
    }

    private function pairScreen(string $name): array
    {
        $pair = $this->postJson('/api/v1/screens/pair')->assertOk()->json('data');
        $id = $this->postJson(self::API.'/screens/claim', ['code' => $pair['code'], 'kind' => 'menu', 'name' => $name])->assertCreated()->json('data.id');
        $this->app['auth']->forgetGuards();
        $token = $this->getJson('/api/v1/screens/pair/'.$pair['poll'])->assertOk()->json('data.token');
        Sanctum::actingAs($this->owner);

        return [$id, $token];
    }

    public function test_each_screen_has_its_playlist_qr_choice_and_wall_categories(): void
    {
        $drinks = Category::query()->forceCreate(['name_ar' => 'مشروبات', 'name_en' => 'Drinks', 'slug' => 'drinks-w', 'is_active' => true]);
        $food = Category::query()->forceCreate(['name_ar' => 'أكل', 'name_en' => 'Food', 'slug' => 'food-w', 'is_active' => true]);
        $this->product('بيبسي', 3, $drinks->id);
        $this->product('برجر', 20, $food->id);
        [$door, $doorToken] = $this->pairScreen('الباب');
        [$wall, $wallToken] = $this->pairScreen('فوق الكاشير ١');

        $this->getJson(self::API.'/screens')->assertOk()->assertJsonCount(2, 'data.categories');
        $this->patchJson(self::API.'/screens/'.$door, ['qr' => 'self', 'playlist' => ['showcase', 'grid'], 'playlist_seconds' => 20])->assertOk()
            ->assertJsonPath('data.settings.qr', 'self')->assertJsonPath('data.settings.playlist', ['showcase', 'grid']);
        $this->patchJson(self::API.'/screens/'.$wall, ['qr' => 'none', 'category_ids' => [$drinks->id]])->assertOk();
        $this->patchJson(self::API.'/screens/'.$wall, ['qr' => 'everything'])->assertUnprocessable();

        $this->app['auth']->forgetGuards();
        $doorFeed = $this->withHeaders(['X-Zad-Screen' => $doorToken])->getJson('/api/v1/screens/feed')->assertOk()->json('data');
        $this->assertNotNull($doorFeed['self_order']);
        $this->assertFalse($doorFeed['show_online_qr']);
        $this->assertSame(['showcase', 'grid'], $doorFeed['screen']['playlist']);
        $this->assertCount(2, $doorFeed['categories']);
        $this->assertIsInt($doorFeed['server_time_ms']);

        $wallFeed = $this->withHeaders(['X-Zad-Screen' => $wallToken])->getJson('/api/v1/screens/feed')->assertOk()->json('data');
        $this->assertNull($wallFeed['self_order']);
        $this->assertFalse($wallFeed['show_online_qr']);
        $this->assertCount(1, $wallFeed['categories']);
        $this->assertSame('مشروبات', $wallFeed['categories'][0]['name']);
    }

    public function test_daypart_offer_replaces_the_offer_card_in_its_hours(): void
    {
        $this->product('فطور', 15);
        $this->putJson(self::API.'/menu', ['dayparts' => [
            ['name' => 'الفطور', 'from' => '06:00', 'to' => '11:00', 'offer_text' => 'فطور كامل', 'offer_price' => '15 ر.س'],
            ['name' => 'السهرة', 'from' => '22:00', 'to' => '02:00', 'offer_text' => 'عرض السهرة'],
        ]])->assertOk();
        $svc = app(CashierScreenService::class);
        $menu = $svc->menu($this->store);
        $this->assertSame('الفطور', $svc->activeDaypart($menu, now()->setTimezone('Asia/Riyadh')->setTime(8, 30))['name']);
        $this->assertSame('السهرة', $svc->activeDaypart($menu, now()->setTimezone('Asia/Riyadh')->setTime(1, 0))['name']);
        $this->assertNull($svc->activeDaypart($menu, now()->setTimezone('Asia/Riyadh')->setTime(15, 0)));
        $this->putJson(self::API.'/menu', ['dayparts' => [['name' => 'x', 'from' => '25:00', 'to' => '02:00']]])->assertUnprocessable();
    }

    public function test_best_sellers_are_marked_and_ready_numbers_reach_the_screen(): void
    {
        $latte = $this->product('لاتيه', 14);
        $this->product('ماء', 1);
        [, $token] = $this->pairScreen('الصالة');
        $sale = $this->postJson(self::API.'/sales', ['items' => [['product_id' => $latte->id, 'quantity' => 3]],
            'payment_method' => 'cash', 'channel' => 'shop', 'order_pager' => true])->assertCreated();
        \Illuminate\Support\Facades\Cache::flush();
        $this->patchJson(self::API.'/orders/'.$sale->json('data.id'), ['status' => 'ready'])->assertOk();

        $this->app['auth']->forgetGuards();
        $feed = $this->withHeaders(['X-Zad-Screen' => $token])->getJson('/api/v1/screens/feed')->assertOk()->json('data');
        $this->assertSame([$latte->id], $feed['hot_product_ids']);
        $hot = collect($feed['categories'][0]['products'])->firstWhere('id', $latte->id);
        $this->assertTrue($hot['is_hot']);
        $this->withHeaders(['X-Zad-Screen' => $token])->getJson('/api/v1/screens/receipt')->assertOk()
            ->assertJsonPath('ready', [(int) $sale->json('data.order.order_no')]);
    }
}
