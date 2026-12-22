<?php

namespace Tests\Feature\Api;

use App\Models\PartnerAccount;
use App\Models\PartnerFamily;
use App\Models\PartnerFamilyProduct;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Family products → supply → stock keeper → one agency invoice per family → the family's sales. */
class PartnerTradeTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\SignsInPartnerWithGoogle;

    private const SIG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggiVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk';

    private User $partnerUser;

    /** @var array<string, string> family tokens by key */
    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->registerPartnerViaGoogle('p1@example.com', [
            'legal_name' => 'مؤسسة بيت عبير', 'unified_number' => '7012345673', 'store_name' => 'بيت عبير',
            'owner_name' => 'عبير', 'phone' => '0551230001', 'pin' => '4821', 'pin_confirmation' => '4821',
        ])->assertCreated();
        $this->partnerUser = User::query()->where('email', 'p1@example.com')->firstOrFail();
        PartnerAccount::query()->firstOrFail()->update(['status' => 'active', 'subscription_ends_at' => now()->addDays(30)]);
        Sanctum::actingAs($this->partnerUser);
        $this->postJson('/api/v1/app/partner/agency/publish')->assertOk();
        $invite = $this->getJson('/api/v1/app/partner/invite')->json('data.token');
        foreach (['a' => '0559998877', 'b' => '0559998866'] as $k => $phone) {
            $this->app['auth']->forgetGuards();
            $this->tokens[$k] = $this->postJson('/api/v1/app/partner-family/register', [
                'invite' => $invite, 'owner_name' => "أم $k", 'store_name' => "مطبخ $k", 'phone' => $phone,
                'national_id' => '1098765432', 'fl_number' => "FL-$k", 'pin' => '1357', 'pin_confirmation' => '1357', 'consent' => true,
            ])->assertCreated()->json('token');
            Sanctum::actingAs($this->partnerUser);
            $id = PartnerFamily::query()->where('phone', $phone)->value('id');
            $this->postJson("/api/v1/app/partner/families/{$id}/approve")->assertOk();
            $this->asFamily($k)->postJson('/api/v1/app/partner-family/contract/sign', ['signature' => self::SIG, 'accepted' => true])->assertOk();
        }
    }

    private function asFamily(string $k): self
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->tokens[$k]);
    }

    private function asPartner(): self
    {
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => '']);
        Sanctum::actingAs($this->partnerUser);

        return $this;
    }

    /** Family adds a product, sends 5, the partner accepts 3 and rejects 2. Returns the product id. */
    private function stocked(string $k, float $price = 10): int
    {
        $pid = $this->asFamily($k)->postJson('/api/v1/app/partner-family/products', ['name' => "كيكة $k", 'price' => $price])
            ->assertCreated()->json('data.id');
        $supply = $this->asFamily($k)->postJson('/api/v1/app/partner-family/supply', ['items' => [['product_id' => $pid, 'qty' => 5]]])
            ->assertCreated()->json('data');
        $this->asPartner()->postJson("/api/v1/app/partner/supply/{$supply['id']}/receive", ['items' => [
            ['id' => $supply['items'][0]['id'], 'accepted' => 3, 'rejected' => 2],
        ]])->assertStatus(422);
        $this->asPartner()->postJson("/api/v1/app/partner/supply/{$supply['id']}/receive", ['items' => [
            ['id' => $supply['items'][0]['id'], 'accepted' => 3, 'rejected' => 2, 'reason' => 'تالف'],
        ]])->assertOk()->assertJsonPath('data.status', 'received');
        $this->asFamily($k)->getJson('/api/v1/app/partner-family/supply')->assertJsonPath('data.0.items.0.qty_rejected', 2)
            ->assertJsonPath('data.0.items.0.reject_reason', 'تالف');

        return $pid;
    }

    public function test_supply_then_sale_invoice_for_one_family_and_family_sees_it(): void
    {
        $pid = $this->stocked('a');
        $this->assertSame(3, PartnerFamilyProduct::query()->find($pid)->stock);
        $familyId = PartnerFamily::query()->where('phone', '0559998877')->value('id');

        $this->asPartner()->getJson('/api/v1/app/partner/sellable')->assertOk()->assertJsonPath('data.0.can_sell', true);
        $sale = $this->asPartner()->postJson('/api/v1/app/partner/sales', [
            'family_id' => $familyId, 'items' => [['product_id' => $pid, 'qty' => 2]], 'payment_method' => 'cash',
        ])->assertCreated()->assertJsonPath('data.seller.store_name', 'مطبخ a')->assertJsonPath('data.seller.fl_number', 'FL-a')
            ->assertJsonPath('data.agent.legal_name', 'مؤسسة بيت عبير')->assertJsonPath('data.vat', 0)->assertJsonPath('data.qr', null)
            ->json('data');
        $this->assertStringStartsWith('AG-', $sale['contract_number']);
        $this->assertSame(20.0, (float) $sale['total']);
        $this->assertSame(1, PartnerFamilyProduct::query()->find($pid)->stock);

        $this->asFamily('a')->getJson('/api/v1/app/partner-family/sales')->assertOk()
            ->assertJsonPath('data.0.invoice_number', $sale['invoice_number'])->assertJsonPath('summary.items_sold', 2);
        $this->asFamily('b')->getJson('/api/v1/app/partner-family/sales')->assertOk()->assertJsonCount(0, 'data');

        // More than the accepted stock is refused.
        $this->asPartner()->postJson('/api/v1/app/partner/sales', [
            'family_id' => $familyId, 'items' => [['product_id' => $pid, 'qty' => 5]], 'payment_method' => 'cash',
        ])->assertStatus(409);
    }

    public function test_one_invoice_never_mixes_two_families(): void
    {
        $a = $this->stocked('a');
        $b = $this->stocked('b');
        $familyA = PartnerFamily::query()->where('phone', '0559998877')->value('id');
        $this->asPartner()->postJson('/api/v1/app/partner/sales', [
            'family_id' => $familyA, 'items' => [['product_id' => $a, 'qty' => 1], ['product_id' => $b, 'qty' => 1]], 'payment_method' => 'card',
        ])->assertStatus(422)->assertJsonPath('errors.items.0', 'الفاتورة لأسرة وحدة بس. أنهِ فاتورة هذي الأسرة، وابدأ فاتورة جديدة للأسرة الثانية.');
        $this->assertSame(3, PartnerFamilyProduct::query()->find($a)->stock);
    }

    public function test_vat_and_zatca_qr_only_when_the_partner_marks_the_family_registered(): void
    {
        $pid = $this->stocked('a', 115);
        $familyId = PartnerFamily::query()->where('phone', '0559998877')->value('id');
        $this->asFamily('a')->patchJson('/api/v1/app/partner-family/me', ['vat_number' => '300000000000003'])->assertOk();
        $sell = fn () => $this->asPartner()->postJson('/api/v1/app/partner/sales', [
            'family_id' => $familyId, 'items' => [['product_id' => $pid, 'qty' => 1]], 'payment_method' => 'cash',
        ])->assertCreated()->json('data');
        $this->assertSame(0.0, (float) $sell()['vat']);                         // a number alone is not enough
        $this->asPartner()->putJson("/api/v1/app/partner/finance/families/{$familyId}/tax-status", ['tax_status' => 'registered'])->assertStatus(422);
        $this->asPartner()->putJson("/api/v1/app/partner/finance/families/{$familyId}/tax-status", ['tax_status' => 'registered', 'vat_number' => '300000000000003'])->assertOk();
        $sale = $sell();
        $this->assertSame(15.0, (float) $sale['vat']);
        $this->assertSame(100.0, (float) $sale['subtotal']);
        $this->assertStringContainsString('300000000000003', base64_decode($sale['qr']));
        $this->asPartner()->putJson("/api/v1/app/partner/finance/families/{$familyId}/tax-status", ['tax_status' => 'review'])->assertOk();
        $this->assertSame(0.0, (float) $sell()['vat']);                         // under review: no VAT until the owner confirms
    }

    public function test_sale_needs_a_signed_contract_and_another_partner_sees_nothing(): void
    {
        $pid = $this->stocked('a');
        $familyId = PartnerFamily::query()->where('phone', '0559998877')->value('id');
        \App\Models\PartnerAgencySignature::query()->where('partner_family_id', $familyId)->update(['status' => 'revoked']);
        $this->asPartner()->postJson('/api/v1/app/partner/sales', [
            'family_id' => $familyId, 'items' => [['product_id' => $pid, 'qty' => 1]], 'payment_method' => 'cash',
        ])->assertStatus(409);

        $this->app['auth']->forgetGuards();
        $this->registerPartnerViaGoogle('p2@example.com', [
            'legal_name' => 'مؤسسة ثانية', 'store_name' => 'ثاني', 'owner_name' => 'سارة',
            'phone' => '0551230002', 'pin' => '1111', 'pin_confirmation' => '1111',
        ])->assertCreated();
        $this->getJson('/api/v1/app/partner/family-products')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/app/partner/supply')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("/api/v1/app/partner/family-products/{$pid}", ['price' => 1])->assertNotFound();
    }

    public function test_shelf_waste_is_shared_and_taken_from_the_partner_profit(): void
    {
        $pid = $this->stocked('a', 10); // 3 on the shelf, the partner keeps 20%
        $this->asPartner()->postJson('/api/v1/app/partner/shelf-waste', ['product_id' => $pid, 'quantity' => 9])->assertStatus(422);
        // 2 pieces × 8 (the family's part) = 16: the family bears 10%, the partner 14.40.
        $this->asPartner()->postJson('/api/v1/app/partner/shelf-waste', ['product_id' => $pid, 'quantity' => 2])->assertCreated()
            ->assertJsonPath('data.family_amount', 1.6)->assertJsonPath('data.partner_amount', 14.4);
        $this->assertSame(1, (int) PartnerFamilyProduct::query()->findOrFail($pid)->stock);
        $this->asPartner()->postJson('/api/v1/app/partner/expenses', ['category' => 'rent', 'amount' => 5,
            'spent_on' => now('Asia/Riyadh')->toDateString()])->assertCreated();
        $data = $this->asPartner()->getJson('/api/v1/app/partner/profit')->assertOk()->json('data');
        $this->assertEqualsWithDelta(-19.4, $data['net_profit'], 0.001);
        $this->deleteJson('/api/v1/app/partner/expenses/'.$data['expense_items'][0]['id'])->assertOk();
        $family = PartnerFamily::query()->where('phone', '0559998877')->value('id');
        $this->asPartner()->putJson("/api/v1/app/partner/families/{$family}/waste-share", ['percent' => 50])->assertOk();
        $this->asPartner()->postJson('/api/v1/app/partner/shelf-waste', ['product_id' => $pid, 'quantity' => 1])->assertCreated()
            ->assertJsonPath('data.family_amount', 4);
    }
}
