<?php

namespace Tests\Feature\Api;

use App\Models\AppProfile;
use App\Models\FamilyCashierGrant;
use App\Models\Product;
use App\Models\ProductiveFamily;
use App\Models\SaleReceipt;
use App\Models\Store;
use App\Models\User;
use App\Services\App\FeatureRollout;
use App\Services\SaleReceiptService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** An optional note on a sale (the shop's own unless shown), and the owner called by the title he or she chose. */
final class SaleNoteAndOwnerTitleTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/app/family/cashier';

    private Store $store;

    private Product $box;

    protected function setUp(): void
    {
        parent::setUp();
        $family = ProductiveFamily::query()->create(['code' => 'PF-NOTE', 'owner_name' => '', 'phone' => '0551113399', 'status' => 'approved']);
        $this->store = Store::query()->create(['productive_family_id' => $family->id, 'name_ar' => 'محل الملاحظات', 'slug' => 'note', 'status' => 'active', 'is_open' => true]);
        $user = User::factory()->create();
        AppProfile::query()->create(['user_id' => $user->id, 'productive_family_id' => $family->id, 'roles' => ['productive_family'], 'active_mode' => 'productive_family']);
        FamilyCashierGrant::query()->create(['productive_family_id' => $family->id, 'source' => 'owner_grant', 'starts_at' => now()->subMinute(), 'ends_at' => now()->addDays(90)]);
        $this->box = Product::query()->forceCreate(['store_id' => $this->store->id, 'name_ar' => 'كرتون كركديه', 'price' => 72, 'status' => 'active',
            'is_available' => true, 'preparation_minutes' => 10, 'package_size' => 'small']);
        Sanctum::actingAs($user);
    }

    private function sell(array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(self::URL.'/sales', $extra + ['items' => [['product_id' => $this->box->id, 'quantity' => 1]], 'payment_method' => 'cash', 'channel' => 'shop']);
    }

    public function test_a_private_note_never_reaches_the_customer(): void
    {
        $res = $this->sell(['note' => 'الدفع بناءً على المباع'])->assertCreated()->assertJsonPath('data.customer_note', null);
        $this->assertStringNotContainsString('بناءً على المباع', $res->getContent());
        $receipt = SaleReceipt::query()->latest('id')->firstOrFail();
        $this->assertSame('الدفع بناءً على المباع', $receipt->note);
        $this->get($res->json('data.url'))->assertOk()->assertDontSee('بناءً على المباع');
        // The shop sees it in its receipts.
        $this->getJson('/api/v1/app/family/receipts')->assertOk()->assertJsonPath('data.0.note', 'الدفع بناءً على المباع');
    }

    public function test_a_note_shown_to_the_customer_is_on_the_invoice(): void
    {
        $res = $this->sell(['note' => 'الدفع <b>بعد</b> البيع', 'note_public' => true])->assertCreated()->assertJsonPath('data.customer_note', 'الدفع <b>بعد</b> البيع');
        $this->get($res->json('data.url'))->assertOk()->assertSee('ملاحظة')->assertDontSee('<b>بعد</b>', false);
        $this->assertStringStartsWith('%PDF', app(SaleReceiptService::class)->pdf(SaleReceipt::query()->latest('id')->firstOrFail()));
        // No note: nothing is written.
        $this->sell(['note' => '   '])->assertCreated();
        $this->assertNull(SaleReceipt::query()->latest('id')->firstOrFail()->note);
        $this->sell(['note' => str_repeat('ا', 201)])->assertStatus(422);
    }

    public function test_the_note_of_a_credit_sale_is_in_the_customers_account(): void
    {
        app(FeatureRollout::class)->save('credit_book', 'all', [], null);
        $id = $this->postJson(self::URL.'/credit/customers', ['name' => 'بقالة المثال', 'phone' => '0500000009'])->assertSuccessful()->json('data.customer.id');
        $this->sell(['payment_method' => 'credit', 'credit_customer_id' => $id, 'note' => 'يدفع كل ما يبيع'])->assertCreated();
        $this->assertDatabaseHas('cashier_credit_entries', ['customer_id' => $id, 'kind' => 'sale', 'note' => 'يدفع كل ما يبيع']);
    }

    public function test_the_owner_is_called_as_chosen(): void
    {
        $label = fn () => collect($this->getJson(self::URL.'/staff')->assertOk()->json('data.staff'))->firstWhere('role', 'owner');
        $this->assertSame(['المالك', 'المالك'], [$label()['role_label'], $label()['name']]);
        $this->getJson(self::URL.'/owner-title')->assertOk()->assertJsonPath('data.value', 'male')->assertJsonCount(2, 'data.options');
        $this->putJson(self::URL.'/owner-title', ['value' => 'x'])->assertStatus(422);
        $this->putJson(self::URL.'/owner-title', ['value' => 'female'])->assertOk()->assertJsonPath('data.value', 'female');
        $this->assertSame(['المالكة', 'المالكة'], [$label()['role_label'], $label()['name']]);
    }
}
