<?php

namespace Tests\Feature\Api;

use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\PartnerOnlineFixture;
use Tests\TestCase;

/**
 * The family supplies a product in one step (picture, name, description, price, quantity, expiry); the partner's
 * stock keeper is notified, approves it into stock (cashier) and, if it chooses, the online store.
 * The family only ever sees the partner's own name.
 */
class PartnerFamilySupplyFlowTest extends TestCase
{
    use PartnerOnlineFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPartnerFixture();
    }

    private function supplyProduct(array $data)
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->familyToken)->post('/api/v1/app/partner-family/supply-product', $data, ['Accept' => 'application/json']);
    }

    public function test_family_supplies_a_new_product_and_the_partner_approves_it_into_stock_and_store(): void
    {
        $this->supplyProduct(['name' => 'معمول', 'price' => 30, 'qty' => 10])->assertStatus(422)->assertJsonValidationErrors('image');

        $res = $this->supplyProduct(['name' => 'معمول', 'description' => 'معمول تمر', 'price' => 30, 'qty' => 10,
            'expires_on' => now()->addDays(10)->toDateString(), 'image' => UploadedFile::fake()->image('m.jpg', 300, 300)])->assertCreated();
        $brand = app(\App\Services\Partners\PartnerFamilyService::class)->brand(\App\Models\PartnerAccount::query()->firstOrFail())['name'];
        $this->assertStringContainsString($brand, $res->json('message'));
        $this->assertStringNotContainsString('الشريك', $res->json('message'));

        $product = DB::table('partner_family_products')->where('name', 'معمول')->first();
        $this->assertSame(0, (int) $product->stock);                          // nothing on sale before approval
        $supply = $res->json('data');
        $this->assertSame('pending', $supply['status']);
        $this->assertSame(1, DB::table('in_app_notifications')->where('title', 'توريد جديد من مطبخ أم محمد')->count());

        $this->par()->postJson("/api/v1/app/partner/supply/{$supply['id']}/receive", [
            'items' => [['id' => $supply['items'][0]['id'], 'accepted' => 9, 'rejected' => 1, 'reason' => 'تغليف']],
            'publish_online' => true,
        ])->assertOk();
        $this->assertSame(9, (int) DB::table('partner_family_products')->where('id', $product->id)->value('stock'));
        $window = Product::query()->where('partner_family_product_id', $product->id)->first();
        $this->assertNotNull($window);                                        // shows in the partner's store
        $this->assertSame('active', $window->status);
        $this->assertTrue(collect($this->par()->getJson('/api/v1/app/partner/sellable')->json('data'))
            ->flatMap(fn ($g) => $g['products'] ?? [])->contains(fn ($p) => $p['id'] === $product->id)); // and in the cashier
    }

    public function test_resupply_of_an_existing_product_needs_only_quantity(): void
    {
        $first = $this->supplyProduct(['name' => 'كيكة', 'price' => 20, 'qty' => 2, 'image' => UploadedFile::fake()->image('k.jpg')])->assertCreated()->json('data');
        $pid = (int) DB::table('partner_family_products')->where('name', 'كيكة')->value('id');
        $again = $this->supplyProduct(['product_id' => $pid, 'qty' => 5])->assertCreated()->json('data');
        $this->assertNotSame($first['id'], $again['id']);
        $this->assertSame(1, DB::table('partner_family_products')->where('name', 'كيكة')->count());
        $this->assertSame(2, DB::table('partner_supply_requests')->count());

        // Without publish_online the product goes to stock and the cashier only.
        $this->par()->postJson("/api/v1/app/partner/supply/{$again['id']}/receive", [
            'items' => [['id' => $again['items'][0]['id'], 'accepted' => 5, 'rejected' => 0]],
        ])->assertOk();
        $this->assertSame(0, Product::query()->where('partner_family_product_id', $pid)->count());
    }
}
