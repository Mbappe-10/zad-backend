<?php

namespace Tests\Feature\Api;

use App\Models\PartnerAccount;
use App\Models\PartnerFamily;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Family portal extras: notifications, alerts, best sellers, settlement request + signed receipt, cashier selling family goods. */
class PartnerFamilyPlusTest extends TestCase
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
        // Throttles share one counter per IP for the family portal; these flows are tested, not their rate limits.
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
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

    private function product(string $name, float $price, int $qty, ?string $expires = null): int
    {
        $pid = $this->fam()->postJson('/api/v1/app/partner-family/products', ['name' => $name, 'price' => $price])->assertCreated()->json('data.id');
        $s = $this->fam()->postJson('/api/v1/app/partner-family/supply', ['items' => [['product_id' => $pid, 'qty' => $qty, 'expires_on' => $expires]]])->json('data');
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

    /** Statement → family approval → payout approval → cash payout, so the family can sign its receipt. */
    private function payOut(int $sid): void
    {
        $this->fam()->postJson("/api/v1/app/partner-family/settlements/{$sid}/approve", ['signature' => self::SIG, 'accepted' => true])->assertOk();
        $this->par()->postJson("/api/v1/app/partner/finance/settlements/{$sid}/approve", ['pin' => '4821'])->assertOk();
        $due = collect($this->par()->getJson('/api/v1/app/partner/finance/settlements')->json('data'))->firstWhere('id', $sid)['families'][0]['due'];
        $this->par()->postJson("/api/v1/app/partner/finance/settlements/{$sid}/pay", ['family_id' => $this->familyId, 'method' => 'cash', 'amount' => $due])->assertOk();
    }

    public function test_notifications_alerts_and_best_sellers(): void
    {
        $cake = $this->product('كيكة', 10, 5, now('Asia/Riyadh')->addDay()->toDateString());
        $bread = $this->product('خبز', 5, 10);
        $this->sell($cake, 4);
        $this->sell($bread, 1);

        $n = $this->fam()->getJson('/api/v1/app/partner-family/notifications')->assertOk();
        $types = collect($n->json('data'))->pluck('type');
        $this->assertTrue($types->contains('account_approve'));
        $this->assertTrue($types->contains('supply_received'));
        $this->assertSame(2, $types->filter(fn ($t) => $t === 'sale')->count());
        $this->assertGreaterThan(0, $n->json('unread'));
        $this->fam()->postJson('/api/v1/app/partner-family/notifications/read')->assertOk();
        $this->fam()->getJson('/api/v1/app/partner-family/notifications')->assertJsonPath('unread', 0);

        $i = $this->fam()->getJson('/api/v1/app/partner-family/insights')->assertOk()->json('data');
        $this->assertSame('كيكة', $i['low_stock'][0]['name']);
        $this->assertSame(1, $i['low_stock'][0]['stock']);
        $this->assertCount(1, $i['low_stock']);
        $this->assertSame('كيكة', $i['expiring'][0]['name']);
        $this->assertSame('كيكة', $i['best_sellers'][0]['name']);
        $this->assertSame(4, $i['best_sellers'][0]['qty']);
    }

    public function test_settlement_request_then_signed_receipt(): void
    {
        $this->fam()->postJson('/api/v1/app/partner-family/settlement-requests')->assertStatus(409);
        $cake = $this->product('كيكة', 10, 5);
        $this->sell($cake, 2);
        $this->fam()->postJson('/api/v1/app/partner-family/settlement-requests', ['note' => 'محتاجة المبلغ'])->assertCreated()
            ->assertJsonPath('data.amount', fn ($v) => abs($v - 16) < 0.001);
        $this->fam()->postJson('/api/v1/app/partner-family/settlement-requests')->assertStatus(409);
        $this->par()->getJson('/api/v1/app/partner/finance/requests')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.family', 'مطبخ أم محمد');

        $sid = $this->par()->postJson('/api/v1/app/partner/finance/settle', ['family_ids' => [$this->familyId]])->assertCreated()->json('data.id');
        $this->par()->getJson('/api/v1/app/partner/finance/requests')->assertJsonCount(0, 'data');
        $dues = $this->fam()->getJson('/api/v1/app/partner-family/dues')->json('data');
        $this->assertNull($dues['pending_request']);
        $this->assertNull($dues['settlements'][0]['acknowledged_at']);

        // The receipt can only be signed once the money was actually paid.
        $this->fam()->postJson("/api/v1/app/partner-family/settlements/{$sid}/acknowledge", ['signature' => self::SIG, 'accepted' => true])->assertStatus(409);
        $this->payOut($sid);
        $this->fam()->postJson("/api/v1/app/partner-family/settlements/{$sid}/acknowledge", ['signature' => self::SIG])->assertStatus(422);
        $this->fam()->postJson("/api/v1/app/partner-family/settlements/{$sid}/acknowledge", ['signature' => self::SIG, 'accepted' => true])->assertOk();
        $this->assertNotNull($this->fam()->getJson('/api/v1/app/partner-family/dues')->json('data.settlements.0.acknowledged_at'));
        $this->par()->getJson('/api/v1/app/partner/finance/settlements')->assertOk()
            ->assertJsonPath('data.0.acks.0.family_id', $this->familyId);
        $this->assertTrue(collect($this->fam()->getJson('/api/v1/app/partner-family/notifications')->json('data'))->pluck('type')->contains('settlement'));
    }

    public function test_partner_cashier_sells_family_goods(): void
    {
        $cake = $this->product('كيكة', 10, 5);
        $goods = $this->par()->getJson('/api/v1/app/family/cashier/family-goods')->assertOk()->json('data');
        $this->assertSame('مطبخ أم محمد', $goods[0]['family']['store_name']);
        $this->assertTrue($goods[0]['can_sell']);
        $sale = $this->par()->postJson('/api/v1/app/family/cashier/family-goods/sales', [
            'family_id' => $this->familyId, 'items' => [['product_id' => $cake, 'qty' => 2]], 'payment_method' => 'card',
        ])->assertCreated()->json('data');
        $this->assertEqualsWithDelta(20, $sale['total'], 0.001);
        $this->par()->getJson('/api/v1/app/family/cashier/family-goods')->assertJsonPath('data.0.products.0.stock', 3);
    }
}
