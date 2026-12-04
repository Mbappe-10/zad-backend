<?php

namespace Tests\Feature\Api;

use App\Models\PartnerAccount;
use App\Models\PartnerFamily;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Partner finance: share per product, families' dues, settlements that never pay twice, reports. */
class PartnerFinanceTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\SignsInPartnerWithGoogle;

    private const SIG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggiVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk';

    private User $partnerUser;

    private string $familyToken;

    private int $familyId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registerPartnerViaGoogle('p1@example.com', [
            'legal_name' => 'مؤسسة بيت عبير', 'store_name' => 'بيت عبير', 'owner_name' => 'عبير',
            'phone' => '0551230001', 'pin' => '4821', 'pin_confirmation' => '4821',
        ])->assertCreated();
        $this->partnerUser = User::query()->where('email', 'p1@example.com')->firstOrFail();
        PartnerAccount::query()->firstOrFail()->update(['status' => 'active', 'subscription_ends_at' => now()->addDays(30)]);
        Sanctum::actingAs($this->partnerUser);
        $this->postJson('/api/v1/app/partner/agency/publish')->assertOk();
        $invite = $this->getJson('/api/v1/app/partner/invite')->json('data.token');
        $this->app['auth']->forgetGuards();
        $this->familyToken = $this->postJson('/api/v1/app/partner-family/register', [
            'invite' => $invite, 'owner_name' => 'أم محمد', 'store_name' => 'مطبخ أم محمد', 'phone' => '0559998877',
            'national_id' => '1098765432', 'pin' => '1357', 'pin_confirmation' => '1357', 'consent' => true,
        ])->assertCreated()->json('token');
        $this->familyId = PartnerFamily::query()->value('id');
        Sanctum::actingAs($this->partnerUser);
        $this->postJson("/api/v1/app/partner/families/{$this->familyId}/approve")->assertOk();
        $this->fam()->postJson('/api/v1/app/partner-family/contract/sign', ['signature' => self::SIG, 'accepted' => true])->assertOk();
    }

    private function fam(): self
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->familyToken);
    }

    private function par(): self
    {
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => '']);
        Sanctum::actingAs($this->partnerUser);

        return $this;
    }

    private function product(string $name, float $price, int $qty): int
    {
        $pid = $this->fam()->postJson('/api/v1/app/partner-family/products', ['name' => $name, 'price' => $price])->assertCreated()->json('data.id');
        $s = $this->fam()->postJson('/api/v1/app/partner-family/supply', ['items' => [['product_id' => $pid, 'qty' => $qty]]])->json('data');
        $this->par()->postJson("/api/v1/app/partner/supply/{$s['id']}/receive", ['items' => [
            ['id' => $s['items'][0]['id'], 'accepted' => $qty, 'rejected' => 0],
        ]])->assertOk();

        return $pid;
    }

    private function sell(int $pid, int $qty): void
    {
        $this->par()->postJson('/api/v1/app/partner/sales', [
            'family_id' => $this->familyId, 'items' => [['product_id' => $pid, 'qty' => $qty]], 'payment_method' => 'cash',
        ])->assertCreated();
    }

    public function test_share_per_product_dues_and_settlement_never_pays_twice(): void
    {
        $cake = $this->product('كيكة', 10, 20);
        $bread = $this->product('خبز', 5, 20);
        $this->par()->postJson('/api/v1/app/partner/finance/rates', ['products' => [['id' => $bread, 'rate' => 18]]])->assertOk();
        $this->sell($cake, 10);   // 100 → 20 share, 80 due
        $this->sell($bread, 4);   // 20  → 3.6 share, 16.4 due

        $sum = $this->par()->getJson('/api/v1/app/partner/finance/summary?unpaid=1')->assertOk()->json('data');
        $this->assertEqualsWithDelta(120, $sum['totals']['sales'], 0.001);
        $this->assertEqualsWithDelta(23.6, $sum['totals']['commission'], 0.001);
        $this->assertEqualsWithDelta(96.4, $sum['totals']['due'], 0.001);
        $this->fam()->getJson('/api/v1/app/partner-family/dues')->assertJsonPath('data.unpaid', fn ($v) => abs($v - 96.4) < 0.001);

        // A rate change later does not touch what was sold.
        $this->par()->postJson('/api/v1/app/partner/finance/rates', ['default_rate' => 30])->assertOk();
        $this->assertEqualsWithDelta(23.6, $this->par()->getJson('/api/v1/app/partner/finance/summary')->json('data.totals.commission'), 0.001);

        $this->par()->postJson('/api/v1/app/partner/finance/settle', ['family_ids' => [$this->familyId]])->assertCreated()
            ->assertJsonPath('data.due', fn ($v) => abs($v - 96.4) < 0.001);
        $this->par()->postJson('/api/v1/app/partner/finance/settle', ['family_ids' => [$this->familyId]])->assertStatus(409);
        $this->assertSame(0, $this->par()->getJson('/api/v1/app/partner/finance/summary?unpaid=1')->json('data.totals.qty'));
        $this->fam()->getJson('/api/v1/app/partner-family/dues')->assertJsonPath('data.unpaid', fn ($v) => (float) $v === 0.0)
            ->assertJsonCount(1, 'data.settlements');

        // New sales after the payment are due again, and the economics show the new default.
        $this->sell($cake, 1);
        $this->assertEqualsWithDelta(7, $this->par()->getJson('/api/v1/app/partner/finance/summary?unpaid=1')->json('data.totals.due'), 0.001);
        $eco = collect($this->par()->getJson('/api/v1/app/partner/finance/economics')->json('data.products'))->keyBy('name');
        $this->assertEqualsWithDelta(3, $eco['كيكة']['partner_per_unit'], 0.001);
        $this->assertEqualsWithDelta(0.9, $eco['خبز']['partner_per_unit'], 0.001);
        $this->assertSame(11, $eco['كيكة']['sold_qty']);
    }

    public function test_detail_and_stock_reports(): void
    {
        $cake = $this->product('كيكة', 10, 5);
        $this->sell($cake, 2);
        $this->par()->getJson('/api/v1/app/partner/finance/detail')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.family', 'مطبخ أم محمد')->assertJsonPath('data.0.qty', 2);
        $this->par()->getJson('/api/v1/app/partner/finance/stock')->assertOk()->assertJsonPath('data.0.received', 5)
            ->assertJsonPath('data.0.sold', 2)->assertJsonPath('data.0.stock', 3);
    }

    public function test_another_partner_cannot_settle_my_families(): void
    {
        $cake = $this->product('كيكة', 10, 5);
        $this->sell($cake, 1);
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => '']);
        $this->registerPartnerViaGoogle('p2@example.com', [
            'legal_name' => 'مؤسسة ثانية', 'store_name' => 'ثاني', 'owner_name' => 'سارة',
            'phone' => '0551230002', 'pin' => '1111', 'pin_confirmation' => '1111',
        ])->assertCreated();
        $this->postJson('/api/v1/app/partner/finance/settle', ['family_ids' => [$this->familyId]])->assertNotFound();
        $this->getJson('/api/v1/app/partner/finance/summary')->assertOk()->assertJsonPath('data.totals.qty', 0);
    }
}
