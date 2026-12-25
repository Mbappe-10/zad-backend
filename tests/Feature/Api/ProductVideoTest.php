<?php

namespace Tests\Feature\Api;

use App\Models\AppProfile;
use App\Models\FamilyStoreGrant;
use App\Models\ProductiveFamily;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** «يتجهز الحين»: gold stores attach a short clip to a product; the home strip shows gold clips only. */
class ProductVideoTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: int, 1: User} */
    private function family(string $code, ?string $plan): array
    {
        $family = ProductiveFamily::query()->create(['code' => 'PF-'.$code, 'owner_name' => $code, 'phone' => '055'.str_pad((string) (crc32($code) % 10000000), 7, '0', STR_PAD_LEFT), 'status' => 'approved']);
        $store = Store::query()->create(['productive_family_id' => $family->id, 'name_ar' => 'متجر '.$code, 'slug' => 'vid-'.strtolower($code), 'status' => 'active', 'is_open' => true]);
        if ($plan) {
            FamilyStoreGrant::query()->create(['productive_family_id' => $family->id, 'plan_code' => $plan, 'source' => 'owner_grant',
                'starts_at' => now()->subMinute(), 'ends_at' => now()->addDays(30)]);
        }
        $user = User::factory()->create();
        AppProfile::query()->create(['user_id' => $user->id, 'productive_family_id' => $family->id, 'roles' => ['productive_family'], 'active_mode' => 'productive_family']);
        $product = DB::table('products')->insertGetId(['store_id' => $store->id, 'name_ar' => 'كبسة '.$code, 'price' => 12,
            'status' => 'active', 'is_available' => true, 'created_at' => now(), 'updated_at' => now()]);

        return [$product, $user];
    }

    public function test_a_gold_store_adds_a_clip_and_it_reaches_the_home_strip(): void
    {
        Storage::fake('public');
        [$product, $user] = $this->family('GOLD', 'gold');
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/app/family/products')->assertOk()->assertJsonPath('meta.videos_enabled', true)->assertJsonPath('meta.video_seconds', 4)->assertJsonPath('meta.video_place', 'market');

        $response = $this->post('/api/v1/app/family/products/'.$product.'/video', [
            'video' => UploadedFile::fake()->create('kabsa.mp4', 900, 'video/mp4'),
        ], ['Accept' => 'application/json'])->assertOk();
        $url = $response->json('data.video_url');
        $this->assertIsString($url);
        // A draft until the family watches it and presses «اعتماد».
        $this->assertNull($response->json('data.video_published_at'));
        Cache::flush();
        $draft = collect($this->getJson('/api/v1/app/bootstrap')->assertOk()->json('featured_products'))->firstWhere('id', $product);
        $this->assertNull($draft['video_url']);

        $this->postJson('/api/v1/app/family/products/'.$product.'/video/publish')->assertOk();
        Cache::flush();
        $home = collect($this->getJson('/api/v1/app/bootstrap')->assertOk()->json('featured_products'))->firstWhere('id', $product);
        $this->assertSame($url, $home['video_url']);
        $this->assertNotNull($home['created_at']);

        $this->deleteJson('/api/v1/app/family/products/'.$product.'/video')->assertOk()->assertJsonPath('data.video_url', null);
    }

    public function test_free_and_silver_stores_cannot_add_clips(): void
    {
        Storage::fake('public');
        foreach (['FREE' => null, 'SILVER' => 'silver'] as $code => $plan) {
            [$product, $user] = $this->family($code, $plan);
            Sanctum::actingAs($user);
            $this->getJson('/api/v1/app/family/products')->assertOk()->assertJsonPath('meta.videos_enabled', false);
            $this->post('/api/v1/app/family/products/'.$product.'/video', [
                'video' => UploadedFile::fake()->create('clip.mp4', 500, 'video/mp4'),
            ], ['Accept' => 'application/json'])->assertForbidden();
        }
    }

    public function test_a_clip_of_a_store_that_lost_gold_is_hidden_from_home(): void
    {
        [$product] = $this->family('LAPSED', null);
        DB::table('products')->where('id', $product)->update(['video_url' => 'https://example.test/clip.mp4', 'video_published_at' => now()]);

        Cache::flush();
        $home = collect($this->getJson('/api/v1/app/bootstrap')->assertOk()->json('featured_products'))->firstWhere('id', $product);
        $this->assertNull($home['video_url']);
    }

    public function test_cloudinary_clips_are_delivered_cut_to_four_seconds(): void
    {
        $this->assertSame(
            'https://res.cloudinary.com/zad/video/upload/so_0,du_4,w_720,c_limit,q_auto:good,ac_none,vc_auto/zad-sync/product-videos/1/a.mp4',
            \App\Services\App\ProductVideoService::deliveryUrl('https://res.cloudinary.com/zad/video/upload/zad-sync/product-videos/1/a.mov'),
        );
        $this->assertSame('https://example.test/a.mp4', \App\Services\App\ProductVideoService::deliveryUrl('https://example.test/a.mp4'));
    }

    public function test_the_platform_adds_a_clip_to_any_familys_product_from_the_dashboard(): void
    {
        Storage::fake('public');
        [$product] = $this->family('DASH', null); // a free family
        $home = function () use ($product): array {
            Cache::flush();

            return collect($this->getJson('/api/v1/app/bootstrap')->assertOk()->json('featured_products'))->firstWhere('id', $product);
        };
        $controller = app(\App\Http\Controllers\Api\Admin\ProductVideoController::class);
        $model = \App\Models\Product::query()->findOrFail($product);
        $upload = \Illuminate\Http\Request::create('/', 'POST', files: ['video' => UploadedFile::fake()->create('ai.mp4', 900, 'video/mp4')]);

        $draft = $controller->store($upload, $model)->getData(true)['data'];
        $this->assertNull($draft['video_published_at']);
        $this->assertNull($home()['video_url']);

        $url = $controller->publish($model->fresh())->getData(true)['data']['video_url'];
        $this->assertSame($url, $home()['video_url']);
        $this->assertArrayNotHasKey('_video_source', $home());

        $controller->destroy($model->fresh());
        $this->assertNull($home()['video_url']);
        $this->assertNull($model->fresh()->video_source);
        // Nobody reaches it without a dashboard sign-in.
        $this->postJson('/api/v1/admin/products/'.$product.'/video/publish')->assertUnauthorized();
    }

    public function test_a_standalone_cashiers_clip_plays_on_its_menu_screens_only(): void
    {
        Storage::fake('public');
        [$product, $user] = $this->family('SHOP', null);
        $store = Store::query()->findOrFail(DB::table('products')->where('id', $product)->value('store_id'));
        $store->forceFill(['status' => 'cashier_only'])->save();
        \App\Models\FamilyCashierGrant::query()->create(['productive_family_id' => $store->productive_family_id, 'source' => 'owner_grant',
            'starts_at' => now()->subMinute(), 'ends_at' => now()->addDays(5)]);
        Sanctum::actingAs($user);
        $menu = fn () => collect(app(\App\Services\App\CashierScreenService::class)->feed($store->fresh())['categories'])->flatMap(fn ($c) => $c['products'])->firstWhere('id', $product);

        $this->getJson('/api/v1/app/family/products')->assertOk()->assertJsonPath('meta.videos_enabled', true)->assertJsonPath('meta.video_place', 'menu');
        $url = $this->post('/api/v1/app/family/products/'.$product.'/video', ['video' => UploadedFile::fake()->create('latte.mp4', 900, 'video/mp4')],
            ['Accept' => 'application/json'])->assertOk()->json('data.video_url');
        $this->assertNull($menu()['video_url'], 'a draft does not play');
        $this->postJson('/api/v1/app/family/products/'.$product.'/video/publish')->assertOk();
        $this->assertSame($url, $menu()['video_url']);

        Cache::flush();
        $this->assertNull(collect($this->getJson('/api/v1/app/bootstrap')->json('featured_products'))->firstWhere('id', $product));
        // Its products are its own: the dashboard does not touch them.
        try {
            app(\App\Http\Controllers\Api\Admin\ProductVideoController::class)->publish(\App\Models\Product::query()->findOrFail($product));
            $this->fail('the dashboard changed a standalone cashier product');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
    }

    public function test_a_gold_familys_market_clip_does_not_play_on_its_cashier_menu(): void
    {
        [$product] = $this->family('GMENU', 'gold');
        DB::table('products')->where('id', $product)->update(['video_url' => 'https://example.test/clip.mp4', 'video_published_at' => now()]);
        $store = Store::query()->findOrFail(DB::table('products')->where('id', $product)->value('store_id'));
        $shown = collect(app(\App\Services\App\CashierScreenService::class)->feed($store)['categories'])->flatMap(fn ($c) => $c['products'])->firstWhere('id', $product);
        $this->assertNull($shown['video_url']);
    }
}
