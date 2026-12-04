<?php

namespace Tests\Feature\Api;

use App\Models\PartnerSettlementRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\PartnerOnlineFixture;
use Tests\TestCase;

/**
 * «طلب سحب المستحقات»: minimum 80, reserve, one open request, cash or bank (validated IBAN), signed request,
 * partner review / reject (due freed) / pay, completion only after the family's signed receipt, locked afterwards.
 */
class PartnerWithdrawalTest extends TestCase
{
    use PartnerOnlineFixture;
    use RefreshDatabase;

    private const IBAN = 'SA0380000000608010167519';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPartnerFixture();
    }

    private int $n = 0;

    private function earn(float $price): void
    {
        $this->sell($this->product('منتج '.(++$this->n), $price, 5), 1);   // family keeps 80% (partner commission 20%)
    }

    private function ask(array $data = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->fam()->postJson('/api/v1/app/partner-family/withdrawals', $data + ['method' => 'cash', 'full' => true, 'signature' => self::$SIG]);
    }

    private static function png(): string
    {
        $im = imagecreatetruecolor(4, 4);
        ob_start();
        imagepng($im);

        return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
    }

    private static function pdf(): string
    {
        return 'data:application/pdf;base64,'.base64_encode("%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
    }

    private function overview(): array
    {
        $this->app['auth']->forgetGuards();

        return $this->fam()->getJson('/api/v1/app/partner-family/withdrawals')->assertOk()->json('data');
    }

    public function test_minimum_80_and_available_balance(): void
    {
        $this->earn(50);                                                      // due 40
        $this->ask()->assertStatus(422);
        $this->assertSame(0, PartnerSettlementRequest::query()->count());
        $this->earn(50);                                                      // due 80: exactly the minimum
        $r = $this->ask()->assertCreated()->json('data');
        $this->assertSame('pending_review', $r['status']);
        $this->assertEqualsWithDelta(80, $r['amount'], 0.001);
        $o = $this->overview();
        $this->assertEqualsWithDelta(0, $o['available'], 0.001);              // reserved: can't be asked again
        $this->assertEqualsWithDelta(80, $o['reserved'], 0.001);
        $this->assertEqualsWithDelta(80, $o['minimum'], 0.001);
    }

    public function test_duplicate_and_back_to_back_requests_reserve_once(): void
    {
        $this->earn(200);
        $this->ask()->assertCreated();
        $this->earn(200);                                                    // new due after the request
        $this->ask()->assertStatus(409);                                      // one open request at a time
        $this->assertSame(1, PartnerSettlementRequest::query()->count());
        $this->assertSame(0, DB::table('partner_settlements')->count());     // no parallel statement: the request is the reserve
    }

    public function test_bank_transfer_needs_a_valid_confirmed_iban(): void
    {
        $this->earn(200);
        $bank = ['method' => 'bank_transfer', 'account_holder' => 'أم محمد', 'bank_name' => 'الراجحي', 'iban_certificate' => self::pdf()];
        $this->ask($bank + ['iban' => 'SA0380000000608010167518', 'iban_confirmation' => 'SA0380000000608010167518'])
            ->assertStatus(422)->assertJsonValidationErrors('iban');
        $this->ask(array_merge($bank, ['iban' => self::IBAN, 'iban_confirmation' => self::IBAN, 'iban_certificate' => null]))
            ->assertStatus(422)->assertJsonValidationErrors('iban_certificate');
        $this->ask(array_merge($bank, ['iban' => self::IBAN, 'iban_confirmation' => self::IBAN, 'iban_certificate' => 'data:image/png;base64,'.base64_encode('not an image at all')]))
            ->assertStatus(422)->assertJsonValidationErrors('iban_certificate');
        $this->ask(array_merge($bank, ['iban' => self::IBAN, 'iban_confirmation' => self::IBAN, 'iban_certificate' => 'data:text/plain;base64,'.base64_encode('hi')]))
            ->assertStatus(422)->assertJsonValidationErrors('iban_certificate');
        $this->ask($bank + ['iban' => self::IBAN, 'iban_confirmation' => 'SA0380000000608010167510'])
            ->assertStatus(422)->assertJsonValidationErrors('iban_confirmation');
        $r = $this->ask($bank + ['iban' => 'sa03 8000 0000 6080 1016 7519', 'iban_confirmation' => self::IBAN])->assertCreated()->json('data');
        $this->assertSame('SA** **** **** **** **** 7519', $r['bank']['iban']);   // the family sees it masked
        $this->assertNotSame(self::IBAN, DB::table('partner_settlement_requests')->value('iban')); // stored encrypted
        $list = $this->par()->getJson('/api/v1/app/partner/finance/withdrawals')->assertOk()->json('data.requests');
        $this->assertSame(self::IBAN, $list[0]['bank']['iban']);              // the partner needs it to transfer

        $id = $r['id'];
        $this->assertSame('%PDF', substr($this->par()->get("/api/v1/app/partner/finance/withdrawals/{$id}/iban-certificate")->assertOk()->getContent(), 0, 4));
        $this->par()->postJson("/api/v1/app/partner/finance/withdrawals/{$id}/approve")->assertStatus(422)->assertJsonValidationErrors('certificate_match');
        $this->par()->postJson("/api/v1/app/partner/finance/withdrawals/{$id}/approve", ['certificate_match' => true])->assertOk()->assertJsonPath('data.status', 'awaiting_payment');
        // Erased once decided: hash, result and reviewer stay; the file is gone and its link closed.
        $row = DB::table('partner_settlement_requests')->find($id);
        $this->assertNull($row->iban_certificate);
        $this->assertNotNull($row->iban_certificate_deleted_at);
        $this->assertNotNull($row->iban_certificate_sha256);
        $this->assertTrue((bool) $row->iban_certificate_match);
        $this->par()->get("/api/v1/app/partner/finance/withdrawals/{$id}/iban-certificate")->assertStatus(410);
        $this->assertSame(1, DB::table('partner_finance_audits')->where('action', 'withdrawal.iban_certificate_erased')->count());
        $this->par()->postJson("/api/v1/app/partner/finance/withdrawals/{$id}/pay", ['reference' => 'TRX-1'])->assertStatus(422); // proof required
        $this->par()->postJson("/api/v1/app/partner/finance/withdrawals/{$id}/pay", ['reference' => 'TRX-1', 'proof' => self::png()])
            ->assertOk()->assertJsonPath('data.status', 'paid_awaiting_ack');
        $this->assertNotNull(DB::table('partner_settlement_requests')->where('id', $id)->value('payout_proof'));   // the transfer proof stays
        $this->app['auth']->forgetGuards();
        $this->fam()->postJson("/api/v1/app/partner-family/withdrawals/{$id}/acknowledge", ['signature' => self::$SIG])->assertOk();
        @mkdir(base_path('ci-previews'), 0777, true);
        file_put_contents(base_path('ci-previews/payout-receipt-bank.pdf'), $this->fam()->get("/api/v1/app/partner-family/withdrawals/{$id}/receipt.pdf")->assertOk()->getContent());
    }

    public function test_reject_frees_the_reserved_due(): void
    {
        $this->earn(200);
        $id = $this->ask()->assertCreated()->json('data.id');
        $this->par()->postJson("/api/v1/app/partner/finance/withdrawals/{$id}/reject", ['reason' => ''])->assertStatus(422);
        $this->par()->postJson("/api/v1/app/partner/finance/withdrawals/{$id}/reject", ['reason' => 'مراجعة المخزون أولاً'])
            ->assertOk()->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.reject_reason', 'مراجعة المخزون أولاً');
        $o = $this->overview();
        $this->assertEqualsWithDelta(160, $o['available'], 0.001);
        $this->assertEqualsWithDelta(0, $o['reserved'], 0.001);
        $this->ask()->assertCreated();                                        // can ask again at once
    }

    public function test_cash_flow_completes_only_after_the_family_signs_the_receipt(): void
    {
        $this->earn(200);
        $id = $this->ask()->assertCreated()->json('data.id');
        $this->app['auth']->forgetGuards();
        $this->fam()->postJson("/api/v1/app/partner-family/withdrawals/{$id}/acknowledge", ['signature' => self::$SIG])->assertStatus(409); // not paid yet
        $this->par()->postJson("/api/v1/app/partner/finance/withdrawals/{$id}/pay", ['received_by' => 'أم محمد'])->assertStatus(409); // not approved
        $this->par()->postJson("/api/v1/app/partner/finance/withdrawals/{$id}/approve")->assertOk();   // cash: no certificate
        $this->par()->postJson("/api/v1/app/partner/finance/withdrawals/{$id}/pay", [])->assertStatus(422)->assertJsonValidationErrors('received_by');
        $this->par()->postJson("/api/v1/app/partner/finance/withdrawals/{$id}/pay", ['received_by' => 'أم محمد', 'place' => 'الفرع'])
            ->assertOk()->assertJsonPath('data.status', 'paid_awaiting_ack');
        $this->assertSame('paid_awaiting_ack', PartnerSettlementRequest::query()->value('status'));   // not completed by the partner
        $this->app['auth']->forgetGuards();
        $this->fam()->postJson("/api/v1/app/partner-family/withdrawals/{$id}/acknowledge", ['signature' => self::$SIG])
            ->assertOk()->assertJsonPath('data.status', 'completed');
        $o = $this->overview();
        $this->assertEqualsWithDelta(160, $o['paid'], 0.001);

        $pdf = $this->fam()->get("/api/v1/app/partner-family/withdrawals/{$id}/receipt.pdf")->assertOk();
        $this->assertSame('%PDF', substr($pdf->getContent(), 0, 4));
        @mkdir(base_path('ci-previews'), 0777, true);
        file_put_contents(base_path('ci-previews/payout-receipt-cash.pdf'), $pdf->getContent());
        $this->assertSame('%PDF', substr($this->par()->get("/api/v1/app/partner/finance/withdrawals/{$id}/receipt.pdf")->assertOk()->getContent(), 0, 4));

        $this->expectException(\RuntimeException::class);                     // a completed receipt is locked
        PartnerSettlementRequest::query()->findOrFail($id)->update(['amount' => 1]);
    }

    public function test_minimum_is_the_partners_setting_and_others_cannot_reach_its_requests(): void
    {
        $this->par()->putJson('/api/v1/app/partner/finance/withdrawal-settings', ['min_withdrawal' => 150, 'cash_enabled' => false])->assertOk();
        $this->par()->putJson('/api/v1/app/partner/finance/withdrawal-settings', ['bank_enabled' => false])->assertStatus(422); // one method stays on
        $this->earn(150);                                                     // due 120 < 150
        $this->ask()->assertStatus(422);
        $this->earn(100);                                                     // due 200
        $this->ask()->assertStatus(422)->assertJsonValidationErrors('method');   // cash switched off by this partner
        $id = $this->ask(['method' => 'bank_transfer', 'account_holder' => 'أم محمد', 'bank_name' => 'الراجحي', 'iban' => self::IBAN,
            'iban_confirmation' => self::IBAN, 'iban_certificate' => self::png()])->assertCreated()->json('data.id');

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/app/partner/finance/withdrawals')->assertForbidden();
        $this->postJson("/api/v1/app/partner/finance/withdrawals/{$id}/approve")->assertForbidden();
        $this->get("/api/v1/app/partner/finance/withdrawals/{$id}/receipt.pdf")->assertForbidden();
        $this->get("/api/v1/app/partner/finance/withdrawals/{$id}/iban-certificate")->assertForbidden();
        $this->getJson("/api/v1/app/partner/finance/withdrawals/{$id}")->assertForbidden();
    }

    public function test_partial_withdrawal_reserves_only_its_amount_and_a_statement_nets_it_once(): void
    {
        $this->earn(250);                                                     // due 200
        $this->ask(['full' => false, 'amount' => 300])->assertStatus(422);    // more than available
        $id = $this->ask(['full' => false, 'amount' => 90])->assertCreated()->json('data.id');
        $o = $this->overview();
        $this->assertEqualsWithDelta(110, $o['available'], 0.001);            // the rest stays available
        $this->assertEqualsWithDelta(90, $o['reserved'], 0.001);

        $d = $this->par()->getJson("/api/v1/app/partner/finance/withdrawals/{$id}")->assertOk()->json('data');
        $this->assertEqualsWithDelta(250, $d['at_request']['sales'], 0.001);   // from the records
        $this->assertSame(1, $d['at_request']['invoices']);
        $this->assertEqualsWithDelta(50, $d['at_request']['commission'], 0.001);
        $this->assertEqualsWithDelta(200, $d['at_request']['available_before'], 0.001);
        $this->assertEqualsWithDelta(110, $d['at_request']['remaining_after'], 0.001);

        $this->par()->postJson('/api/v1/app/partner/finance/settle', ['family_ids' => [$this->familyId]])->assertStatus(409); // open request blocks
        $this->par()->postJson("/api/v1/app/partner/finance/withdrawals/{$id}/approve")->assertOk();
        $this->par()->postJson("/api/v1/app/partner/finance/withdrawals/{$id}/pay", ['received_by' => 'أم محمد'])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->fam()->postJson("/api/v1/app/partner-family/withdrawals/{$id}/acknowledge", ['signature' => self::$SIG])->assertOk();

        // A later statement pays only what is left (200 - 90), and absorbs the withdrawal once.
        $s = $this->par()->postJson('/api/v1/app/partner/finance/settle', ['family_ids' => [$this->familyId]])->assertCreated()->json('data');
        $this->assertEqualsWithDelta(110, $s['family_total'] ?? collect($s['families'])->sum('due'), 0.001);
        $this->assertNotNull(PartnerSettlementRequest::query()->value('absorbed_settlement_id'));
        $this->assertEqualsWithDelta(0, $this->overview()['available'], 0.001);
    }

    public function test_certificate_erase_is_retried_and_held_for_disputes(): void
    {
        $this->earn(200);
        $id = $this->ask(['method' => 'bank_transfer', 'account_holder' => 'أم محمد', 'bank_name' => 'الراجحي', 'iban' => self::IBAN,
            'iban_confirmation' => self::IBAN, 'iban_certificate' => self::png()])->assertCreated()->json('data.id');
        DB::table('partner_settlement_requests')->where('id', $id)->update(['retention_hold' => true]);
        $this->par()->postJson("/api/v1/app/partner/finance/withdrawals/{$id}/reject", ['reason' => 'الاسم ما يطابق الشهادة', 'certificate_match' => false])->assertOk();
        $this->assertNotNull(DB::table('partner_settlement_requests')->where('id', $id)->value('iban_certificate'));   // kept under hold
        DB::table('partner_settlement_requests')->where('id', $id)->update(['retention_hold' => false]);
        $this->artisan('partners:purge-iban-certificates')->assertSuccessful();   // the retry job
        $row = DB::table('partner_settlement_requests')->find($id);
        $this->assertNull($row->iban_certificate);
        $this->assertFalse((bool) $row->iban_certificate_match);
        $this->assertNotNull($row->iban_certificate_reviewed_by);
    }
}
