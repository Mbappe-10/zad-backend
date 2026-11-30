<?php

namespace Tests\Feature\Api;

use App\Models\Product;
use App\Models\ProductiveFamily;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdBannerProductImageTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_banner_needs_only_the_product_and_shows_its_main_photo(): void
    {
        $family = ProductiveFamily::query()->create(['code' => 'PF-ADS1', 'owner_name' => 'أسرة', 'phone' => '0551112222', 'status' => 'approved']);
        $store = Store::query()->create(['productive_family_id' => $family->id, 'name_ar' => 'حوامض تولين', 'slug' => 'tolin', 'status' => 'active', 'is_open' => true]);
        $photo = 'https://res.cloudinary.com/demo/image/upload/qamar.jpg';
        $product = Product::query()->forceCreate([
            'store_id' => $store->id, 'name_ar' => 'قمر الدين بنكهة التوت', 'price' => 7, 'status' => 'active',
            'is_available' => true, 'preparation_minutes' => 5, 'package_size' => 'small', 'images' => [$photo],
        ]);

        Sanctum::actingAs(User::factory()->create(['is_platform_owner' => true]));

        $option = collect($this->getJson('/api/admin/ads/options')->assertOk()->json('data.products'))->firstWhere('id', $product->id);
        $this->assertSame($photo, $option['image_url']);

        $this->postJson('/api/admin/ads', [
            'code' => 'QAMAR',
            'titleAr' => 'قمر الدين بالتوت',
            'productId' => $product->id,
            'status' => 'active',
            'visible' => true,
        ])->assertSuccessful();

        \Illuminate\Support\Facades\Cache::flush();
        $response = $this->getJson('/api/v1/app/bootstrap')->assertOk();
        $banner = collect($response->json('data.banners') ?? $response->json('banners') ?? [])->first();
        $this->assertNotNull($banner, 'the ad reaches the app');
        $this->assertSame($photo, $banner['media_url']);
    }

    public function test_every_active_ad_reaches_the_app_and_the_ad_code_is_not_a_coupon(): void
    {
        $family = ProductiveFamily::query()->create(['code' => 'PF-ADS2', 'owner_name' => 'أسرة', 'phone' => '0551113333', 'status' => 'approved']);
        $store = Store::query()->create(['productive_family_id' => $family->id, 'name_ar' => 'سوبو', 'slug' => 'sobo-ads', 'status' => 'active', 'is_open' => true]);
        $products = collect(['حبحبوه', 'كركديه', 'ثلج توت'])->map(fn (string $name, int $i) => Product::query()->forceCreate([
            'store_id' => $store->id, 'name_ar' => $name, 'price' => 5 + $i, 'status' => 'active',
            'is_available' => true, 'preparation_minutes' => 5, 'package_size' => 'small', 'images' => ["https://res.cloudinary.com/demo/image/upload/p{$i}.jpg"],
        ]));

        Sanctum::actingAs(User::factory()->create(['is_platform_owner' => true]));

        foreach ($products as $i => $product) {
            $this->postJson('/api/admin/ads', [
                'code' => 'AD-'.(1000 + $i),
                'titleAr' => $product->name_ar,
                'productId' => $product->id,
                'status' => 'active',
                'visible' => true,
                'startDate' => now()->toDateString(),
                // ending today still counts as live today
                'endDate' => $i === 0 ? now()->toDateString() : '',
            ])->assertSuccessful();
        }

        \Illuminate\Support\Facades\Cache::flush();
        $response = $this->getJson('/api/v1/app/bootstrap')->assertOk();
        $banners = collect($response->json('data.banners') ?? $response->json('banners') ?? []);

        $this->assertCount(3, $banners);
        $this->assertEqualsCanonicalizing($products->pluck('name_ar')->all(), $banners->pluck('product_name_ar')->all());
        $this->assertTrue($banners->every(fn (array $banner) => $banner['coupon_code'] === null));
    }
}
