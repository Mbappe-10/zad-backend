<?php

namespace Tests\Feature\Api;

use App\Models\PartnerAccount;
use App\Models\PartnerFamily;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * P1: returns (credit notes) on agency invoices and the settlement workflow
 * (statement → family approval → payout approval → payout with proof → signed receipt).
 */
class PartnerReturnsSettlementsTest extends TestCase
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


    private function sellLines(array $lines): array
    {
        return $this->par()->postJson('/api/v1/app/partner/sales', [
            'family_id' => $this->familyId, 'items' => $lines, 'payment_method' => 'cash',
        ])->assertCreated()->json('data');
    }

    private function returnLines(int $saleId, array $items, ?string $key = null)
    {
        return $this->par()->postJson("/api/v1/app/partner/sales/{$saleId}/returns", [
            'items' => $items, 'reason' => 'العميل رجّعها', 'refund_method' => 'cash', 'idempotency_key' => $key,
        ]);
    }

    private function lineId(int $saleId, int $index = 0): int
    {
        return (int) $this->par()->getJson("/api/v1/app/partner/sales/{$saleId}/returnable")->json("data.returnable.{$index}.sale_item_id");
    }

    private function totals(): array
    {
        return $this->par()->getJson('/api/v1/app/partner/finance/summary')->json('data.totals');
    }

    private function settle(): int
    {
        return (int) $this->par()->postJson('/api/v1/app/partner/finance/settle', ['family_ids' => [$this->familyId]])->assertCreated()->json('data.id');
    }

    private function stock(int $pid): int
    {
        return (int) DB::table('partner_family_products')->where('id', $pid)->value('stock');
    }

    // TEST-039 + TEST-035: a full return is its own credit note; the invoice never changes.
    public function test_full_return_reverses_everything_and_keeps_the_invoice(): void
    {
        $cake = $this->product('كيكة', 10, 5);
        $sale = $this->sellLines([['product_id' => $cake, 'qty' => 3]]);
        $invoiceBefore = DB::table('partner_sales')->where('id', $sale['id'])->first();
        $itemsBefore = DB::table('partner_sale_items')->where('partner_sale_id', $sale['id'])->get();

        $cn = $this->returnLines($sale['id'], [['sale_item_id' => $this->lineId($sale['id']), 'qty' => 3, 'condition' => 'resellable']])
            ->assertCreated()->json('data');
        $this->assertStringStartsWith('CN-', $cn['number']);
        $this->assertEqualsWithDelta(30, $cn['total'], 0.001);
        $this->assertSame(5, $this->stock($cake));
        $this->assertEquals($invoiceBefore, DB::table('partner_sales')->where('id', $sale['id'])->first());
        $this->assertEquals($itemsBefore, DB::table('partner_sale_items')->where('partner_sale_id', $sale['id'])->get());

        $t = $this->totals();
        $this->assertEqualsWithDelta(0, $t['sales'], 0.001);
        $this->assertEqualsWithDelta(0, $t['commission'], 0.001);
        $this->assertEqualsWithDelta(0, $t['due'], 0.001);
        $this->assertEqualsWithDelta(30, $t['returned'], 0.001);
        $kinds = collect($this->par()->getJson('/api/v1/app/partner/finance/detail')->json('data'))->pluck('kind')->all();
        $this->assertSame(['sale', 'return'], $kinds);
        $this->assertSame($cn['number'], $this->par()->getJson("/api/v1/app/partner/sales/{$sale['id']}")->json('data.returns.0.number'));
        $this->assertTrue(collect($this->fam()->getJson('/api/v1/app/partner-family/notifications')->json('data'))->pluck('type')->contains('return'));
    }

    // TEST-040 + TEST-042: partial returns reverse the frozen share exactly, to the halala.
    public function test_partial_returns_add_up_exactly_to_the_original_line(): void
    {
        $cake = $this->product('كيكة', 10, 5);
        $this->par()->postJson('/api/v1/app/partner/finance/rates', ['products' => [['id' => $cake, 'rate' => 33.33]]])->assertOk();
        $sale = $this->sellLines([['product_id' => $cake, 'qty' => 3]]);
        $line = DB::table('partner_sale_items')->where('partner_sale_id', $sale['id'])->first();
        $item = $this->lineId($sale['id']);
        // A later rate change never touches what was sold.
        $this->par()->postJson('/api/v1/app/partner/finance/rates', ['products' => [['id' => $cake, 'rate' => 50]]])->assertOk();

        foreach ([1, 1, 1] as $q) {
            $this->returnLines($sale['id'], [['sale_item_id' => $item, 'qty' => $q, 'condition' => 'resellable']])->assertCreated();
        }
        $back = DB::table('partner_return_items')->where('partner_sale_item_id', $item)->get();
        $this->assertSame(['3.33', '3.33', '3.34'], $back->pluck('commission_amount')->map(fn ($v) => number_format((float) $v, 2))->all());
        $this->assertSame(round((float) $line->commission_amount, 2), round((float) $back->sum('commission_amount'), 2));
        $this->assertSame(round((float) $line->family_amount, 2), round((float) $back->sum('family_amount'), 2));
        $this->assertSame(round((float) $line->line_total, 2), round((float) $back->sum('line_total'), 2));
        $this->assertEqualsWithDelta(0, $this->totals()['commission'], 0.0001);
        $this->assertEqualsWithDelta(0, $this->totals()['due'], 0.0001);
    }

    // TEST-041: no more than sold, and one submit is one credit note.
    public function test_returns_never_exceed_the_sold_quantity_or_repeat(): void
    {
        $cake = $this->product('كيكة', 10, 5);
        $sale = $this->sellLines([['product_id' => $cake, 'qty' => 2]]);
        $item = $this->lineId($sale['id']);
        $this->returnLines($sale['id'], [['sale_item_id' => $item, 'qty' => 3, 'condition' => 'resellable']])->assertStatus(422);
        $a = $this->returnLines($sale['id'], [['sale_item_id' => $item, 'qty' => 1, 'condition' => 'resellable']], 'k-1')->assertCreated()->json('data.number');
        $b = $this->returnLines($sale['id'], [['sale_item_id' => $item, 'qty' => 1, 'condition' => 'resellable']], 'k-1')->assertCreated()->json('data.number');
        $this->assertSame($a, $b);
        $this->assertSame(1, DB::table('partner_returns')->count());
        $this->returnLines($sale['id'], [['sale_item_id' => $item, 'qty' => 2, 'condition' => 'resellable']])->assertStatus(422);
        $this->returnLines($sale['id'], [['sale_item_id' => $item, 'qty' => 1, 'condition' => 'resellable']])->assertCreated();
        $this->returnLines($sale['id'], [['sale_item_id' => $item, 'qty' => 1, 'condition' => 'resellable']])->assertStatus(422);
        $this->par()->postJson("/api/v1/app/partner/sales/{$sale['id']}/returns", ['items' => [['sale_item_id' => $item, 'qty' => 1, 'condition' => 'resellable']], 'refund_method' => 'cash'])
            ->assertStatus(422)->assertJsonValidationErrors('reason');
    }

    public function test_damaged_or_expired_food_never_goes_back_on_sale(): void
    {
        $cake = $this->product('كيكة', 10, 5);
        $sale = $this->sellLines([['product_id' => $cake, 'qty' => 2]]);
        $item = $this->lineId($sale['id']);
        $this->returnLines($sale['id'], [['sale_item_id' => $item, 'qty' => 1, 'condition' => 'expired']])->assertCreated();
        $this->returnLines($sale['id'], [['sale_item_id' => $item, 'qty' => 1, 'condition' => 'damaged']])->assertCreated();
        $this->assertSame(3, $this->stock($cake));
        $report = collect($this->par()->getJson('/api/v1/app/partner/finance/stock')->json('data'))->firstWhere('product', 'كيكة');
        $this->assertSame(2, $report['returned']);
        $this->assertSame(0, $report['restocked']);
    }

    // TEST-043: a return after the family was paid stays open and comes off its next statement.
    public function test_return_after_payout_is_deducted_from_the_next_statement(): void
    {
        $cake = $this->product('كيكة', 10, 10);
        $sale = $this->sellLines([['product_id' => $cake, 'qty' => 2]]);
        $sid = $this->settle();
        $this->payOut($sid);
        $paidLine = DB::table('partner_sale_items')->where('partner_sale_id', $sale['id'])->value('partner_settlement_id');
        $this->returnLines($sale['id'], [['sale_item_id' => $this->lineId($sale['id']), 'qty' => 1, 'condition' => 'resellable']])->assertCreated();
        $this->assertSame($paidLine, DB::table('partner_sale_items')->where('partner_sale_id', $sale['id'])->value('partner_settlement_id'));
        $this->assertSame(1, DB::table('partner_settlement_payouts')->count()); // the paid record stays

        $dues = $this->fam()->getJson('/api/v1/app/partner-family/dues')->json('data');
        $this->assertEqualsWithDelta(-8, $dues['unpaid'], 0.001);
        $this->par()->postJson('/api/v1/app/partner/finance/settle', ['family_ids' => [$this->familyId]])->assertStatus(409);

        $this->sellLines([['product_id' => $cake, 'qty' => 3]]); // +24 due
        $sid2 = $this->settle();
        $s2 = collect($this->par()->getJson('/api/v1/app/partner/finance/settlements')->json('data'))->firstWhere('id', $sid2);
        $this->assertEqualsWithDelta(16, $s2['due'], 0.001);
        $this->assertSame(['return', 'sale'], collect($this->par()->getJson("/api/v1/app/partner/finance/settlements/{$sid2}/lines")->json('data'))->pluck('kind')->unique()->sort()->values()->all());
    }

    // TEST-033/034 for credit notes: VAT only when the invoice had it, fully reversed on a full return.
    public function test_vat_is_reversed_only_for_a_vat_registered_family(): void
    {
        $this->fam()->patchJson('/api/v1/app/partner-family/me', ['vat_number' => '310000000000003'])->assertOk();
        $this->par()->putJson("/api/v1/app/partner/finance/families/{$this->familyId}/tax-status", ['tax_status' => 'registered', 'vat_number' => '310000000000003'])->assertOk();
        $cake = $this->product('كيكة', 23, 5);
        $sale = $this->sellLines([['product_id' => $cake, 'qty' => 3]]);
        $this->assertEqualsWithDelta(9, $sale['vat'], 0.001);
        $item = $this->lineId($sale['id']);
        $one = $this->returnLines($sale['id'], [['sale_item_id' => $item, 'qty' => 1, 'condition' => 'resellable']])->assertCreated()->json('data');
        $this->assertEqualsWithDelta(3, $one['vat'], 0.001);
        $this->assertNotEmpty($one['qr']);
        $rest = $this->returnLines($sale['id'], [['sale_item_id' => $item, 'qty' => 2, 'condition' => 'resellable']])->assertCreated()->json('data');
        $this->assertEqualsWithDelta(9, $one['vat'] + $rest['vat'], 0.001);

        $this->fam()->patchJson('/api/v1/app/partner-family/me', ['vat_number' => null])->assertOk();
        $sale2 = $this->sellLines([['product_id' => $cake, 'qty' => 1]]);
        $plain = $this->returnLines($sale2['id'], [['sale_item_id' => $this->lineId($sale2['id']), 'qty' => 1, 'condition' => 'resellable']])->json('data');
        $this->assertEqualsWithDelta(0, $plain['vat'], 0.001);
        $this->assertNull($plain['qr']);
    }

    // TEST-044/045/046/047: every step in order, no double payout, proof kept, approval is not a receipt.
    public function test_settlement_workflow_in_order_with_proof_and_receipt(): void
    {
        $cake = $this->product('كيكة', 10, 10);
        $this->sellLines([['product_id' => $cake, 'qty' => 5]]); // due 40
        $sid = $this->settle();
        $url = "/api/v1/app/partner/finance/settlements/{$sid}";

        $this->par()->postJson("{$url}/approve")->assertStatus(409);                       // families first
        $this->fam()->postJson("/api/v1/app/partner-family/settlements/{$sid}/acknowledge", ['signature' => self::SIG, 'accepted' => true])->assertStatus(409);
        $this->fam()->postJson("/api/v1/app/partner-family/settlements/{$sid}/dispute", ['reason' => 'ناقص قطعة'])->assertOk();
        $this->assertSame('disputed', $this->fam()->getJson('/api/v1/app/partner-family/dues')->json('data.settlements.0.status'));

        // The partner cancels: the lines are open again, the record stays.
        $this->par()->postJson("{$url}/cancel", ['reason' => 'نراجع الكميات'])->assertOk();
        $this->assertSame('cancelled', DB::table('partner_settlements')->where('id', $sid)->value('status'));
        $this->assertEqualsWithDelta(40, $this->fam()->getJson('/api/v1/app/partner-family/dues')->json('data.unpaid'), 0.001);

        $sid = $this->settle();
        $url = "/api/v1/app/partner/finance/settlements/{$sid}";
        $this->fam()->postJson("/api/v1/app/partner-family/settlements/{$sid}/approve", ['signature' => self::SIG, 'accepted' => true])->assertOk();
        $dues = $this->fam()->getJson('/api/v1/app/partner-family/dues')->json('data');
        $this->assertSame('approved', $dues['settlements'][0]['statement']['state']);
        $this->assertNull($dues['settlements'][0]['acknowledged_at']);   // approving the statement is not a receipt
        $this->assertEqualsWithDelta(40, $dues['in_process'], 0.001);

        $this->par()->postJson("{$url}/pay", ['family_id' => $this->familyId, 'method' => 'cash', 'amount' => 40])->assertStatus(409); // not approved
        $this->par()->postJson("{$url}/approve")->assertOk();
        $this->par()->postJson("{$url}/pay", ['family_id' => $this->familyId, 'method' => 'bank_transfer', 'amount' => 40])->assertStatus(422);
        $this->par()->postJson("{$url}/pay", ['family_id' => $this->familyId, 'method' => 'cash', 'amount' => 39.99])->assertStatus(422);
        $proof = 'data:image/png;base64,'.base64_encode(str_repeat('P', 300));
        $this->par()->postJson("{$url}/pay", ['family_id' => $this->familyId, 'method' => 'bank_transfer', 'reference' => 'TRX-778', 'amount' => 40, 'proof' => $proof])->assertOk();
        $this->par()->postJson("{$url}/pay", ['family_id' => $this->familyId, 'method' => 'cash', 'amount' => 40])->assertStatus(409);
        $this->assertSame('paid', DB::table('partner_settlements')->where('id', $sid)->value('status'));
        $this->assertSame(hash('sha256', str_repeat('P', 300)), DB::table('partner_settlement_payouts')->value('proof_sha256'));

        $this->fam()->postJson("/api/v1/app/partner-family/settlements/{$sid}/acknowledge", ['signature' => self::SIG, 'accepted' => true])->assertOk();
        $doc = $this->par()->getJson("{$url}/families/{$this->familyId}/receipt")->assertOk()->json('data');
        $this->assertSame('TRX-778', $doc['payout']['reference']);
        $this->assertSame(self::SIG, $doc['receipt']['signature']);
        $this->assertSame(self::SIG, $doc['statement']['signature']);
        $this->assertSame($proof, $doc['payout']['proof']);
        $this->fam()->getJson("/api/v1/app/partner-family/settlements/{$sid}/receipt")->assertOk()->assertJsonPath('data.payout.amount', fn ($v) => abs($v - 40) < 0.001);
        $this->assertEqualsWithDelta(40, $this->fam()->getJson('/api/v1/app/partner-family/dues')->json('data.paid'), 0.001);

        $actions = collect($this->par()->getJson('/api/v1/app/partner/finance/audits')->json('data'))->pluck('action');
        foreach (['settlement.statement_created', 'settlement.statement_disputed', 'settlement.cancelled', 'settlement.statement_approved',
            'settlement.payout_approved', 'settlement.paid', 'settlement.receipt_signed'] as $a) {
            $this->assertTrue($actions->contains($a), "missing audit {$a}");
        }
    }

    public function test_large_payout_needs_the_cashier_pin(): void
    {
        $big = $this->product('ذبيحة', 3000, 1);
        $this->sellLines([['product_id' => $big, 'qty' => 1]]); // due 2400 > 2000
        $sid = $this->settle();
        $this->fam()->postJson("/api/v1/app/partner-family/settlements/{$sid}/approve", ['signature' => self::SIG, 'accepted' => true])->assertOk();
        $url = "/api/v1/app/partner/finance/settlements/{$sid}/approve";
        $this->par()->postJson($url)->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->par()->postJson($url, ['pin' => '0000'])->assertStatus(422);
        $this->par()->postJson($url, ['pin' => '4821'])->assertOk();
    }

    // TEST-048: the family waits N days (5 by default) between requests.
    public function test_settlement_request_waiting_period(): void
    {
        $cake = $this->product('كيكة', 10, 10);
        $this->sellLines([['product_id' => $cake, 'qty' => 1]]);
        $this->fam()->postJson('/api/v1/app/partner-family/settlement-requests')->assertCreated();
        $this->fam()->deleteJson('/api/v1/app/partner-family/settlement-requests')->assertOk();
        $this->assertSame('cancelled', DB::table('partner_settlement_requests')->value('status'));
        $this->fam()->postJson('/api/v1/app/partner-family/settlement-requests')->assertCreated(); // a withdrawn request does not count
        $this->settle();
        $this->sellLines([['product_id' => $cake, 'qty' => 1]]);
        $this->fam()->postJson('/api/v1/app/partner-family/settlement-requests')->assertStatus(409);
        $this->assertNotNull($this->fam()->getJson('/api/v1/app/partner-family/dues')->json('data.next_request_at'));
        $this->travel(6)->days();
        $this->fam()->postJson('/api/v1/app/partner-family/settlement-requests')->assertCreated();
    }

    public function test_pending_supply_can_be_withdrawn_by_the_family_only(): void
    {
        $pid = $this->fam()->postJson('/api/v1/app/partner-family/products', ['name' => 'خبز', 'price' => 5])->assertCreated()->json('data.id');
        $s = $this->fam()->postJson('/api/v1/app/partner-family/supply', ['items' => [['product_id' => $pid, 'qty' => 3]]])->json('data');
        $this->fam()->postJson("/api/v1/app/partner-family/supply/{$s['id']}/cancel")->assertOk();
        $this->fam()->postJson("/api/v1/app/partner-family/supply/{$s['id']}/cancel")->assertStatus(409);
        $this->assertSame('cancelled', DB::table('partner_supply_requests')->where('id', $s['id'])->value('status'));
    }

    // TEST-071: rate changes are logged with before and after.
    public function test_rate_changes_are_audited(): void
    {
        $cake = $this->product('كيكة', 10, 1);
        $this->par()->postJson('/api/v1/app/partner/finance/rates', ['default_rate' => 25, 'products' => [['id' => $cake, 'rate' => 18]]])->assertOk();
        $rows = collect($this->par()->getJson('/api/v1/app/partner/finance/audits?action=rate')->json('data'));
        $this->assertEquals(['rate' => 20], $rows->firstWhere('action', 'rate.default_changed')['before']);
        $this->assertEquals(['rate' => 25], $rows->firstWhere('action', 'rate.default_changed')['after']);
        $this->assertEquals(['rate' => 18], $rows->firstWhere('action', 'rate.product_changed')['after']);
        $this->expectException(\LogicException::class);
        \App\Models\PartnerFinanceAudit::query()->firstOrFail()->update(['reason' => 'x']);
    }

    // TEST-073-like: the cashier finds the invoice by number and returns under the employee's name.
    public function test_cashier_returns_by_invoice_number(): void
    {
        $cake = $this->product('كيكة', 10, 5);
        $sale = $this->sellLines([['product_id' => $cake, 'qty' => 2]]);
        $found = $this->par()->getJson('/api/v1/app/family/cashier/family-goods/invoice?number='.$sale['invoice_number'])->assertOk()->json('data');
        $this->assertSame(2, $found['returnable'][0]['returnable']);
        $this->par()->postJson("/api/v1/app/family/cashier/family-goods/sales/{$sale['id']}/returns", [
            'items' => [['sale_item_id' => $found['returnable'][0]['sale_item_id'], 'qty' => 1, 'condition' => 'resellable']],
            'reason' => 'تغيير رأي', 'refund_method' => 'cash',
        ])->assertCreated();
        $this->par()->getJson('/api/v1/app/family/cashier/family-goods/invoice?number=AGI-999-999')->assertNotFound();
    }

    public function test_another_partner_cannot_return_or_pay_mine(): void
    {
        $cake = $this->product('كيكة', 10, 5);
        $sale = $this->sellLines([['product_id' => $cake, 'qty' => 2]]);
        $sid = $this->settle();
        $item = $this->lineId($sale['id']);
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => '']);
        $this->registerPartnerViaGoogle('p2@example.com', [
            'legal_name' => 'مؤسسة ثانية', 'store_name' => 'ثاني', 'owner_name' => 'سارة',
            'phone' => '0551230002', 'pin' => '1111', 'pin_confirmation' => '1111',
        ])->assertCreated();
        $this->postJson("/api/v1/app/partner/sales/{$sale['id']}/returns", ['items' => [['sale_item_id' => $item, 'qty' => 1, 'condition' => 'resellable']], 'reason' => 'x x x', 'refund_method' => 'cash'])->assertNotFound();
        $this->postJson("/api/v1/app/partner/finance/settlements/{$sid}/cancel", ['reason' => 'x x x'])->assertNotFound();
        $this->getJson("/api/v1/app/partner/finance/settlements/{$sid}/families/{$this->familyId}/receipt")->assertNotFound();
        $this->assertSame(0, DB::table('partner_returns')->count());
    }

    public function test_new_financial_tables_refuse_deletes(): void
    {
        $cake = $this->product('كيكة', 10, 5);
        $sale = $this->sellLines([['product_id' => $cake, 'qty' => 2]]);
        $this->returnLines($sale['id'], [['sale_item_id' => $this->lineId($sale['id']), 'qty' => 1, 'condition' => 'resellable']])->assertCreated();
        foreach (['partner_returns', 'partner_sale_items'] as $table) {
            try {
                DB::transaction(fn () => DB::table($table)->delete());
                $this->fail("{$table} rows were deleted");
            } catch (\Illuminate\Database\QueryException $e) {
                $this->assertTrue(PartnerRecordsProtectionTest::isForeignKeyRefusal($e), $e->getMessage());
            }
        }
    }

    // Settlements recorded before the payout step are not «paid» until the family confirms them.
    public function test_legacy_settlements_stay_unverified_until_the_family_signs(): void
    {
        $cake = $this->product('كيكة', 10, 5);
        $this->sellLines([['product_id' => $cake, 'qty' => 2]]); // due 16
        $sid = $this->settle();
        DB::table('partner_settlements')->where('id', $sid)->update(['status' => 'legacy_unverified']);
        $dues = $this->fam()->getJson('/api/v1/app/partner-family/dues')->json('data');
        $this->assertEqualsWithDelta(0, $dues['paid'], 0.001);
        $this->assertEqualsWithDelta(16, $dues['legacy_unverified'], 0.001);
        $this->assertEqualsWithDelta(0, $dues['in_process'], 0.001);
        $this->assertSame('legacy', $dues['settlements'][0]['payout']['method']);
        $this->assertFalse($dues['settlements'][0]['payout']['verified']);

        $this->fam()->postJson("/api/v1/app/partner-family/settlements/{$sid}/acknowledge", ['signature' => self::SIG, 'accepted' => true])->assertOk();
        $dues = $this->fam()->getJson('/api/v1/app/partner-family/dues')->json('data');
        $this->assertEqualsWithDelta(16, $dues['paid'], 0.001);
        $this->assertEqualsWithDelta(0, $dues['legacy_unverified'], 0.001);
        $this->assertTrue($dues['settlements'][0]['payout']['verified']);
        $this->assertSame('legacy_unverified', DB::table('partner_settlements')->where('id', $sid)->value('status')); // status never rewritten
    }
}
