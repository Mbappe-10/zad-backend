<?php

namespace Tests\Feature\Api;

use App\Models\AppProfile;
use App\Models\CashierMaterial;
use App\Models\FamilyCashierGrant;
use App\Models\FamilyStoreGrant;
use App\Models\Product;
use App\Models\ProductiveFamily;
use App\Models\SaleReceipt;
use App\Models\Store;
use App\Models\User;
use App\Services\App\CashierPricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Discounts on single lines, prices at the counter, options, and recipes in grams. */
class CashierPricingTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/app/family/cashier';

    private Store $store;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $plan = \App\Models\FamilyStorePlan::query()->where('code', 'cashier_pro')->first();
        $plan?->update(['capabilities' => array_replace((array) $plan->capabilities, ['trial_enabled' => false])]);
        $family = ProductiveFamily::query()->create(['code' => 'PF-PRC', 'owner_name' => 'سلطان', 'phone' => '0551112222', 'status' => 'approved']);
        $this->store = Store::query()->create(['productive_family_id' => $family->id, 'name_ar' => 'سوبو', 'slug' => 'prc', 'status' => 'active', 'is_open' => true]);
        $this->store->forceFill(['vat_number' => '300987654300003', 'tax_trade_name' => 'مؤسسة سوبو'])->save();
        $this->owner = User::factory()->create();
        AppProfile::query()->create(['user_id' => $this->owner->id, 'productive_family_id' => $family->id, 'roles' => ['productive_family'], 'active_mode' => 'productive_family']);
        FamilyStoreGrant::query()->create(['productive_family_id' => $family->id, 'plan_code' => 'gold', 'source' => 'owner_grant', 'starts_at' => now()->subMinute(), 'ends_at' => now()->addDays(30)]);
        FamilyCashierGrant::query()->create(['productive_family_id' => $family->id, 'source' => 'owner_grant', 'starts_at' => now()->subMinute(), 'ends_at' => now()->addDays(30)]);
        Sanctum::actingAs($this->owner);
    }

    private function product(string $name, float $price, ?float $before = null): Product
    {
        return Product::query()->forceCreate(['store_id' => $this->store->id, 'name_ar' => $name, 'price' => $price, 'compare_at_price' => $before,
            'status' => 'active', 'is_available' => true, 'preparation_minutes' => 10, 'package_size' => 'small']);
    }

    private function sell(array $items, array $extra = [], string $base = self::BASE): \Illuminate\Testing\TestResponse
    {
        return $this->postJson($base.'/sales', $extra + ['items' => $items, 'payment_method' => 'cash', 'channel' => 'shop']);
    }

    private function material(array $data): int
    {
        return $this->postJson(self::BASE.'/materials', $data)->assertCreated()->json('data.id');
    }

    public function test_each_line_has_its_own_discount_on_the_invoice_and_in_the_return(): void
    {
        $tamr = $this->product('تمر هندي', 2);
        $fro = $this->product('فرو فرو', 2.5);
        $plain = $this->product('كركديه', 2, 3);
        $sale = $this->sell([
            ['product_id' => $tamr->id, 'quantity' => 30, 'discount_percent' => 17],
            ['product_id' => $fro->id, 'quantity' => 35, 'discount_percent' => 12],
            ['product_id' => $plain->id, 'quantity' => 1],
        ], ['vat' => true, 'customer_name' => 'حوامض', 'customer_vat_number' => '311789448500003', 'customer_street' => 'خالد نحاس', 'customer_city' => 'مكة'])->assertCreated()->json('data');
        // 30 × 1.66 + 35 × 2.20 + 2
        $this->assertEquals(128.8, $sale['subtotal']);
        $this->assertEquals(0, $sale['discount']);
        $this->assertEquals(148.12, $sale['total']);
        $this->assertEquals([1.66, 2.0, 17.0], [$sale['items'][0]['unit_price'], $sale['items'][0]['base_price'], $sale['items'][0]['discount_percent']]);
        // «السعر قبل الخصم» of the product shows by itself, and is not a discount the cashier gave.
        $this->assertEquals(3, $sale['items'][2]['base_price']);
        $this->assertEquals([150.5, 21.7], [$sale['base_total'], $sale['savings']]);
        $this->assertEquals(20.7, SaleReceipt::query()->findOrFail($sale['id'])->line_discount);

        $path = parse_url($sale['url'], PHP_URL_PATH);
        $this->get($path)->assertOk()->assertSee('وفّرت')->assertSee('21.70')->assertSee('1.66');
        $this->assertStringStartsWith('%PDF', $pdf = $this->get($path.'/pdf')->assertOk()->getContent());
        \Illuminate\Support\Facades\File::ensureDirectoryExists(base_path('ci-previews'));
        file_put_contents(base_path('ci-previews/invoice-a4.pdf'), $pdf);
        $this->putJson(self::BASE.'/receipt-style', ['style' => 'thermal'])->assertOk();
        $this->get($path)->assertOk()->assertSee('وفّرت');
        file_put_contents(base_path('ci-previews/invoice-long.pdf'), $this->get($path.'/pdf')->assertOk()->getContent());
        $html = view('receipts.sale', ['r' => $sale, 'images' => [], 'qr' => false])->render();
        $this->assertStringContainsString('السعر الأساسي', $html);
        $this->assertStringContainsString('خالد نحاس، مكة', $html);

        // The money back is what was paid for that very line.
        $this->postJson(self::BASE.'/receipts/'.$sale['id'].'/returns', ['lines' => [['line' => 0, 'quantity' => 10]], 'reason' => 'تالف', 'refund_method' => 'cash'])
            ->assertCreated()->assertJsonPath('data.subtotal', 16.6)->assertJsonPath('data.total', 19.09);

        // Reports count it as a discount.
        $day = $this->getJson(self::BASE.'/staff-sales')->assertOk()->json('data.staff.0');
        $this->assertEquals(20.7, $day['discounts']);
    }

    public function test_old_sales_without_line_discounts_are_unchanged(): void
    {
        $p = $this->product('تمر هندي', 2);
        $sale = $this->sell([['product_id' => $p->id, 'quantity' => 30]], ['discount' => 9])->assertCreated()->json('data');
        $this->assertEquals([60, 9, 51], [$sale['subtotal'], $sale['discount'], $sale['total']]);
        $this->assertFalse($sale['has_base']);
        $this->assertArrayNotHasKey('base_price', $sale['items'][0]);
        $this->get(parse_url($sale['url'], PHP_URL_PATH))->assertOk()->assertDontSee('وفّرت');
        $this->sell([['product_id' => $p->id, 'quantity' => 1, 'discount_percent' => 5]], ['discount' => 1])->assertStatus(422);
        $this->sell([['product_id' => $p->id, 'quantity' => 1, 'discount_percent' => 101]])->assertStatus(422);
    }

    public function test_a_partner_cashier_keeps_its_receipts_as_they_are(): void
    {
        \App\Models\PartnerAccount::query()->create(['productive_family_id' => $this->store->productive_family_id, 'legal_name' => 'بيت سوبو', 'status' => 'active', 'zad_commission_rate' => 5]);
        $p = $this->product('كركديه', 2, 3);
        $sale = $this->sell([['product_id' => $p->id, 'quantity' => 1]])->assertCreated()->assertJsonPath('data.total', 2)->json('data');
        $this->assertFalse($sale['has_base']);
    }

    public function test_an_employee_stays_within_the_limit_the_owner_set(): void
    {
        $p = $this->product('تمر هندي', 10);
        $join = function (int $max): string {
            Sanctum::actingAs($this->owner);
            $m = $this->postJson(self::BASE.'/staff', ['name' => 'نوف '.$max, 'role' => 'supervisor', 'pin' => '48'.str_pad((string) $max, 2, '0', STR_PAD_LEFT), 'max_discount_percent' => $max])->assertCreated()->json('data');
            Sanctum::actingAs(User::factory()->create());
            $this->postJson('/api/v1/app/staff/join', ['code' => $m['invite']['code']])->assertOk();
            $base = '/api/v1/app/staff/'.$m['id'].'/cashier';
            $this->postJson($base.'/shift/open', ['opening_cash' => 0])->assertCreated();

            return $base;
        };
        $base = $join(10);
        $this->sell([['product_id' => $p->id, 'quantity' => 1, 'discount_percent' => 17]], [], $base)->assertStatus(422);
        $this->sell([['product_id' => $p->id, 'quantity' => 1, 'discount_percent' => 10]], [], $base)->assertCreated()->assertJsonPath('data.total', 9);
        $this->sell([['product_id' => $p->id, 'quantity' => 1]], ['discount' => 2], $base)->assertStatus(422);
        $this->putJson($base.'/products/'.$p->id.'/pricing', ['shop_price' => 1, 'recipe' => [], 'options' => []])->assertNotFound(); // the sheet is not on the employees' routes
        // Permission with a limit of zero gives nothing.
        $base = $join(0);
        $this->sell([['product_id' => $p->id, 'quantity' => 1]], ['discount' => 1], $base)->assertStatus(422);
    }

    public function test_ice_cup_recipe_in_grams_with_options_two_prices_and_stock(): void
    {
        $ice = $this->material(['name' => 'ثلج', 'unit' => 'كيس', 'quantity' => 1, 'unit_cost' => 20, 'pack_size' => 20000, 'use_unit' => 'جم']);
        $syrup = $this->material(['name' => 'شراب', 'unit' => 'جالون', 'quantity' => 2, 'unit_cost' => 100, 'pack_size' => 10000, 'use_unit' => 'مل']);
        $cup = $this->material(['name' => 'كوب', 'kind' => 'packaging', 'unit' => 'كرتون', 'quantity' => 1, 'unit_cost' => 200, 'pack_size' => 1000, 'use_unit' => 'حبة']);
        $sticker = $this->material(['name' => 'ملصق', 'kind' => 'packaging', 'unit' => 'حبة', 'quantity' => 100, 'unit_cost' => 0.05]);
        $p = $this->product('كوب ثلج', 2.5);
        $plain = [['material_id' => $ice, 'amount' => 150], ['material_id' => $cup, 'amount' => 1], ['material_id' => $sticker, 'amount' => 1]];
        $saved = $this->putJson(self::BASE."/products/{$p->id}/pricing", [
            'shop_price' => 2, 'online_extra_cost' => 0.3, 'made_to_order' => true, 'recipe' => $plain,
            'options' => [
                ['name' => 'سادة', 'price' => 2, 'recipe' => $plain],
                ['name' => 'بنكهة', 'price' => 2.5, 'recipe' => [...$plain, ['material_id' => $syrup, 'amount' => 30]]],
            ],
        ])->assertOk()->json('data');
        $this->assertEquals([0.4, 1.6], [$saved['unit_cost'], $saved['profit']]);
        $this->assertEquals([0.7, 1.8], [$saved['options'][1]['unit_cost'], $saved['options'][1]['profit']]);
        $this->assertEquals([150, 'جم'], [$saved['recipe'][0]['amount'], $saved['recipe'][0]['amount_unit']]);

        // The market keeps its price; the counter and its screens show the shop price.
        $this->assertEquals(2.5, collect($this->getJson("/api/v1/app/stores/{$this->store->id}/products")->json('products'))->firstWhere('id', $p->id)['price']);
        $counter = $this->getJson(self::BASE.'/products')->assertOk()->json('data.0');
        $this->assertEquals(2, $counter['price']);
        $this->assertSame(['سادة', 'بنكهة'], array_column($counter['options'], 'name'));

        $flavoured = $saved['options'][1]['id'];
        $sale = $this->sell([['product_id' => $p->id, 'option_id' => $flavoured, 'quantity' => 2]])->assertCreated()->json('data');
        $this->assertSame('كوب ثلج — بنكهة', $sale['items'][0]['name']);
        $this->assertEquals(5, $sale['total']);
        $left = fn (int $id) => CashierMaterial::query()->findOrFail($id)->quantity;
        $this->assertEqualsWithDelta(1 - 300 / 20000, $left($ice), 0.000001);
        $this->assertEqualsWithDelta(2 - 60 / 10000, $left($syrup), 0.000001);
        $this->assertEqualsWithDelta(98, $left($sticker), 0.000001);
        // The same receipt never takes twice.
        app(\App\Services\App\CashierInventoryService::class)->applySale(SaleReceipt::query()->findOrFail($sale['id']));
        $this->assertEqualsWithDelta(98, $left($sticker), 0.000001);

        // Reports use the option's cost and the product's own name.
        $this->assertEquals(3.6, $this->getJson(self::BASE.'/owner-dashboard')->assertOk()->json('data.today.profit'));
        $this->assertSame('كوب ثلج', $this->getJson(self::BASE.'/product-sales')->assertOk()->json('data.products.0.name'));

        // «زاد AI» gives the same numbers as the sheet.
        $ask = fn (string $q) => json_encode($this->postJson(self::BASE.'/zad-ai/ask', ['text' => $q])->assertOk()->json('data'), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('product_cost', $a = $ask('كم يكلفني كوب الثلج؟'));
        $this->assertStringContainsString('0.7 ر.س', $a);
        $this->assertStringContainsString('1.8 ر.س', $a);
        // 2.50 − 17% = 2.08 (2.075 up), less 0.70
        $this->assertStringContainsString('1.38 ر.س', $ask('كم ربحي في كوب الثلج بعد خصم 17%؟'));

        // The bag turned out to be 15 kg: recipes keep their grams, the cost follows.
        $this->patchJson(self::BASE."/materials/{$ice}", ['pack_size' => 15000, 'use_unit' => 'جم'])->assertOk();
        $this->patchJson(self::BASE."/materials/{$ice}", ['pack_size' => null])->assertStatus(422);
        $snap = collect($this->getJson(self::BASE.'/inventory')->assertOk()->json('data.products'))->firstWhere('id', $p->id);
        $this->assertEquals(0.45, $snap['unit_cost']);
        $this->assertEquals(150, $snap['recipe'][0]['amount']);

        // An option taken off the list cannot be sold, and its past sales keep their cost.
        $this->putJson(self::BASE."/products/{$p->id}/pricing", ['shop_price' => 2, 'recipe' => $plain, 'options' => []])->assertOk()->assertJsonPath('data.options', []);
        $this->sell([['product_id' => $p->id, 'option_id' => $flavoured, 'quantity' => 1]])->assertStatus(422);
        $this->assertGreaterThan(0, $this->getJson(self::BASE.'/owner-dashboard')->json('data.today.profit'));
    }

    public function test_fixed_costs_tell_how_many_pieces_cover_the_month(): void
    {
        $sticker = $this->material(['name' => 'ملصق', 'unit' => 'حبة', 'quantity' => 100, 'unit_cost' => 1]);
        $p = $this->product('كركديه', 3);
        $this->putJson(self::BASE."/products/{$p->id}/pricing", ['shop_price' => null, 'recipe' => [['material_id' => $sticker, 'amount' => 1]], 'options' => []])->assertOk();
        $this->getJson(self::BASE.'/inventory')->assertOk()->assertJsonPath('data.coverage.units', null);
        \App\Services\App\ZadAi\ZadAiSettings::save($this->store->id, ['fixed_costs' => ['rent' => 5000, 'salaries' => 1000, 'utilities' => 0, 'other' => 0]]);
        $this->sell([['product_id' => $p->id, 'quantity' => 4]])->assertCreated();
        $this->getJson(self::BASE.'/inventory')->assertOk()->assertJsonPath('data.coverage.units', 3000);
        // Not made to order: a sale leaves the ingredients to the production runs.
        $this->assertEqualsWithDelta(100, CashierMaterial::query()->findOrFail($sticker)->quantity, 0.0001);
    }

    public function test_discount_is_rounded_in_halalas(): void
    {
        $this->assertSame(1.66, CashierPricingService::discounted(2, 17));
        $this->assertSame(2.08, CashierPricingService::discounted(2.5, 17));
        $this->assertSame(0.58, CashierPricingService::discounted(1.15, 50));
        $this->assertSame(0.0, CashierPricingService::discounted(9.99, 100));
    }
}
