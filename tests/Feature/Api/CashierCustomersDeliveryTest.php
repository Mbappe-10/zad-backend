<?php

namespace Tests\Feature\Api;

use App\Models\AppProfile;
use App\Models\FamilyCashierGrant;
use App\Models\PartnerAccount;
use App\Models\Product;
use App\Models\ProductiveFamily;
use App\Models\SaleReceipt;
use App\Models\Store;
use App\Models\User;
use App\Services\App\FeatureRollout;
use App\Services\App\MapLinkService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** What a wholesale shop asked for: names written once, branches of one owner, an exact price, delivery, and no sign-out while selling. */
final class CashierCustomersDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/app/family/cashier';

    private Store $store;

    private User $owner;

    private Product $box;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->owner, $this->store, $this->box] = $this->shop('SB1', '0551113341');
    }

    /** @return array{User, Store, Product} */
    private function shop(string $code, string $phone): array
    {
        $family = ProductiveFamily::query()->create(['code' => 'PF-'.$code, 'owner_name' => 'محل', 'phone' => $phone, 'status' => 'approved']);
        $store = Store::query()->create(['productive_family_id' => $family->id, 'name_ar' => 'محل '.$code, 'slug' => strtolower($code), 'status' => 'active', 'is_open' => true]);
        $user = User::factory()->create();
        AppProfile::query()->create(['user_id' => $user->id, 'productive_family_id' => $family->id, 'roles' => ['productive_family'], 'active_mode' => 'productive_family']);
        FamilyCashierGrant::query()->create(['productive_family_id' => $family->id, 'source' => 'owner_grant', 'starts_at' => now()->subMinute(), 'ends_at' => now()->addDays(90)]);
        $product = Product::query()->forceCreate(['store_id' => $store->id, 'name_ar' => 'كرتون كركديه', 'price' => 72, 'status' => 'active',
            'is_available' => true, 'preparation_minutes' => 10, 'package_size' => 'small']);

        return [$user, $store, $product];
    }

    private function sell(array $extra = [], array $line = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(self::URL.'/sales', $extra + ['items' => [$line + ['product_id' => $this->box->id, 'quantity' => 1]], 'payment_method' => 'cash', 'channel' => 'shop']);
    }

    public function test_a_name_written_once_comes_back_with_its_phone_vat_and_place(): void
    {
        Sanctum::actingAs($this->owner);
        $this->sell(['customer_name' => 'قرمشيات  النخيل', 'customer_phone' => '055 999 8877', 'customer_vat_number' => '300000000000013',
            'delivery' => ['mode' => 'own', 'fee' => 17, 'latitude' => 21.42, 'longitude' => 39.82, 'note' => 'الباب الخلفي']])->assertCreated();
        $this->getJson(self::URL.'/customers?q=النخيل')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'قرمشيات النخيل')
            ->assertJsonPath('data.0.phone', '0559998877')->assertJsonPath('data.0.vat_number', '300000000000013')
            ->assertJsonPath('data.0.latitude', 21.42)->assertJsonPath('data.0.place_note', 'الباب الخلفي');
        $this->getJson(self::URL.'/customers?q='.urlencode('٠٥٥٩٩'))->assertJsonCount(1, 'data');
        // A later sale without a place keeps the place.
        $this->sell(['customer_name' => 'قرمشيات النخيل', 'customer_phone' => '0559998877'])->assertCreated();
        $this->getJson(self::URL.'/customers?q=قرمشيات')->assertJsonCount(1, 'data')->assertJsonPath('data.0.longitude', 39.82);
        $this->getJson(self::URL.'/customers?q=%25')->assertJsonCount(0, 'data');
    }

    public function test_names_on_older_receipts_are_found_and_another_shop_never_sees_them(): void
    {
        SaleReceipt::query()->create(['public_token' => str_repeat('a', 40), 'sale_type' => 'quick', 'channel' => 'shop', 'store_id' => $this->store->id,
            'productive_family_id' => $this->store->productive_family_id, 'customer_name' => 'مؤسسة قديمة', 'customer_phone' => '0551231234', 'subtotal' => 5,
            'delivery_fee' => 0, 'discount' => 0, 'total' => 5, 'items' => [], 'status' => 'paid', 'issued_at' => now()->subMonth()]);
        Sanctum::actingAs($this->owner);
        $this->getJson(self::URL.'/customers?q=قديمة')->assertJsonPath('data.0.phone', '0551231234');
        [$other] = $this->shop('SB2', '0551113342');
        Sanctum::actingAs($other);
        $this->getJson(self::URL.'/customers?q=قديمة')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_the_exact_price_reaches_the_receipt_and_never_goes_up(): void
    {
        Sanctum::actingAs($this->owner);
        $this->sell([], ['final_price' => 52])->assertCreated()->assertJsonPath('data.total', 52)
            ->assertJsonPath('data.items.0.discount_percent', 27.78)->assertJsonPath('data.items.0.base_price', 72);
        $this->sell([], ['final_price' => 71.99, 'quantity' => 3])->assertCreated()->assertJsonPath('data.total', 215.97);
        $this->sell([], ['final_price' => 73])->assertStatus(422);
    }

    public function test_own_delivery_is_a_line_on_the_same_invoice_and_free_delivery_costs_nothing(): void
    {
        Sanctum::actingAs($this->owner);
        $this->sell(['delivery' => ['mode' => 'own', 'fee' => 17], 'discount' => 2])->assertCreated()->assertJsonPath('data.total', 87)
            ->assertJsonPath('data.items.1.name', 'توصيل')->assertJsonPath('data.items.1.delivery', true)->assertJsonPath('data.delivery.fee', 17);
        $this->sell(['delivery' => ['mode' => 'own', 'fee' => 0]])->assertCreated()->assertJsonPath('data.total', 72)->assertJsonCount(1, 'data.items');
        $this->sell(['delivery' => ['mode' => 'own', 'latitude' => 21.4]])->assertStatus(422);
    }

    public function test_the_delivery_of_a_credit_sale_is_owed_with_it_and_branches_share_a_phone(): void
    {
        app(FeatureRollout::class)->save('credit_book', 'pilot', [$this->store->id], null);
        Sanctum::actingAs($this->owner);
        $one = $this->postJson(self::URL.'/credit/customers', ['name' => 'النخيل فرع الوادي', 'phone' => '0559998877'])->assertCreated()->json('data.customer.id');
        $branch = ['name' => 'النخيل فرع الخنساء', 'phone' => '0559998877'];
        $this->postJson(self::URL.'/credit/customers', $branch)->assertStatus(422)->assertJsonPath('message', 'هذا الجوال مسجل باسم «النخيل فرع الوادي».');
        $two = $this->postJson(self::URL.'/credit/customers', $branch + ['another_branch' => true])->assertCreated()->json('data.customer.id');
        $this->postJson(self::URL.'/credit/customers', $branch + ['another_branch' => true])->assertStatus(422);
        // Changing something else in a branch does not ask again.
        $this->patchJson(self::URL.'/credit/customers/'.$two, $branch + ['credit_limit' => 500])->assertOk();
        $this->sell(['payment_method' => 'credit', 'credit_customer_id' => $two, 'delivery' => ['mode' => 'own', 'fee' => 15]])->assertCreated();
        $this->getJson(self::URL.'/credit/customers/'.$two)->assertJsonPath('data.customer.balance', 87);
        $this->getJson(self::URL.'/credit/customers/'.$one)->assertJsonPath('data.customer.balance', 0);
        $this->assertSame(['النخيل فرع الخنساء', 'النخيل فرع الوادي'], collect($this->getJson(self::URL.'/customers?q=النخيل')->json('data'))->pluck('name')->sort()->values()->all());
    }

    public function test_a_partner_cashier_stays_as_it_was(): void
    {
        PartnerAccount::query()->create(['productive_family_id' => $this->store->productive_family_id, 'legal_name' => 'شريك', 'status' => 'active', 'zad_commission_rate' => 5]);
        Sanctum::actingAs($this->owner);
        $this->sell(['customer_name' => 'عميل الشريك'])->assertCreated();
        $this->assertDatabaseCount('cashier_customers', 0);
        $this->getJson(self::URL.'/customers?q=عميل')->assertOk()->assertJsonCount(0, 'data');
        $this->sell(['delivery' => ['mode' => 'own', 'fee' => 5]])->assertStatus(422);
        $this->getJson(self::URL)->assertJsonPath('data.sale_tools', []);
    }

    public function test_a_shop_that_is_selling_is_not_signed_out(): void
    {
        $token = $this->owner->createToken('zad-mobile-app', ['*'], now()->addHours(6));
        $ends = fn () => $token->accessToken->fresh()->expires_at;
        $first = $ends();
        $this->withToken($token->plainTextToken)->getJson(self::URL.'/owner-dashboard');
        $this->assertTrue($ends()->equalTo($first), 'A page that refreshes itself is not work.');
        $this->travel(5)->hours();
        $this->app['auth']->forgetGuards();
        $this->withToken($token->plainTextToken)->postJson(self::URL.'/sales', ['items' => [['product_id' => $this->box->id, 'quantity' => 1]],
            'payment_method' => 'cash', 'channel' => 'shop'])->assertCreated();
        $this->assertEqualsWithDelta(12 * 3600, now()->diffInSeconds($ends()), 10);
        $this->travel(12)->hours();
        $this->travel(1)->minutes();
        $this->app['auth']->forgetGuards();
        $this->withToken($token->plainTextToken)->getJson(self::URL)->assertUnauthorized();
    }

    public function test_a_pasted_place_is_read_only_from_map_sites(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'maps.app.goo.gl/abc' => Http::response('', 302, ['Location' => 'https://www.google.com/maps/place/X/@21.1,39.1,17z/data=!3d21.4225!4d39.8262']),
            'maps.app.goo.gl/bad' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest?q=21.4,39.8']),
            'maps.app.goo.gl/page' => Http::response('<meta content="https://maps.google.com/maps/api/staticmap?center=21.5%2C39.9&amp;zoom=16">'),
        ]);
        $maps = app(MapLinkService::class);
        $this->assertSame(['latitude' => 21.4225, 'longitude' => 39.8262], $maps->resolve('موقعي https://maps.app.goo.gl/abc'));
        $this->assertSame(['latitude' => 21.5, 'longitude' => 39.9], $maps->resolve('https://maps.app.goo.gl/page'));
        $this->assertSame(['latitude' => 21.4, 'longitude' => 39.8], $maps->resolve('https://maps.google.com/maps?q=21.4%2C39.8&z=17&hl=ar'));
        $this->assertSame(['latitude' => 21.4, 'longitude' => 39.8], $maps->resolve('https://maps.apple.com/?ll=21.4,39.8&q=Pin'));
        $this->assertSame(['latitude' => 21.4, 'longitude' => 39.8], $maps->resolve('٢١٫٤، ٣٩٫٨'));
        $this->assertNull($maps->resolve('https://maps.app.goo.gl/bad'));
        $this->assertNull($maps->resolve('https://example.com/?q=21.4,39.8'));
        $this->assertNull($maps->resolve('https://maps.google.com/?q=48.85,2.35'));
        Sanctum::actingAs($this->owner);
        $this->postJson(self::URL.'/places/resolve', ['text' => 'https://maps.app.goo.gl/abc'])->assertOk()->assertJsonPath('data.latitude', 21.4225);
        $this->postJson(self::URL.'/places/resolve', ['text' => 'مكة'])->assertStatus(422);
    }
}
