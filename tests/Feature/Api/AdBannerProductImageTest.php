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
        // `code` is the ad's own identifier, never a discount code for the customer.
        $this->assertNull($banner['coupon_code']);
    }

    public function test_the_ad_identifier_is_never_shown_as_a_coupon(): void
    {
        $family = ProductiveFamily::query()->create(['code' => 'PF-ADS2', 'owner_name' => 'أسرة', 'phone' => '0551112223', 'status' => 'approved']);
        $store = Store::query()->create(['productive_family_id' => $family->id, 'name_ar' => 'حوامض', 'slug' => 'tolin-2', 'status' => 'active', 'is_open' => true]);
        $product = Product::query()->forceCreate([
            'store_id' => $store->id, 'name_ar' => 'فشار دقه', 'price' => 5, 'status' => 'active',
            'is_available' => true, 'preparation_minutes' => 10, 'package_size' => 'small',
            'images' => ['https://res.cloudinary.com/demo/image/upload/popcorn.jpg'],
        ]);
        Sanctum::actingAs(User::factory()->create(['is_platform_owner' => true]));
        $this->postJson('/api/admin/ads', [
            'code' => 'AD-76705723', 'titleAr' => 'فشار دقه', 'productId' => $product->id, 'status' => 'active', 'visible' => true,
        ])->assertSuccessful();

        \Illuminate\Support\Facades\Cache::flush();
        $response = $this->getJson('/api/v1/app/bootstrap')->assertOk();
        $banner = collect($response->json('data.banners') ?? $response->json('banners') ?? [])->first();
        $this->assertNotNull($banner);
        $this->assertNull($banner['coupon_code']);
    }
}
