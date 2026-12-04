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

        return $this->fam()->postJson('/api/v1/app/partner-family/withdrawals', $data + ['method' => 'cash', 'signature' => self::$SIG]);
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
        $this->assertSame(1, DB::table('partner_settlements')->count());
    }

    public function test_bank_transfer_needs_a_valid_confirmed_iban(): void
    {
        $this->earn(200);
        $bank = ['method' => 'bank_transfer', 'account_holder' => 'أم محمد', 'bank_name' => 'الراجحي'];
        $this->ask($bank + ['iban' => 'SA0380000000608010167518', 'iban_confirmation' => 'SA0380000000608010167518'])
            ->assertStatus(422)->assertJsonValidationErrors('iban');
        $this->ask($bank + ['iban' => self::IBAN, 'iban_confirmation' => 'SA0380000000608010167510'])
            ->assertStatus(422)->assertJsonValidationErrors('iban_confirmation');
        $r = $this->ask($bank + ['iban' => 'sa03 8000 0000 6080 1016 7519', 'iban_confirmation' => self::IBAN])->assertCreated()->json('data');
        $this->assertSame('SA** **** **** **** **** 7519', $r['bank']['iban']);   // the family sees it masked
        $this->assertNotSame(self::IBAN, DB::table('partner_settlement_requests')->value('iban')); // stored encrypted
        $list = $this->par()->getJson('/api/v1/app/partner/finance/withdrawals')->assertOk()->json('data.requests');
        $this->assertSame(self::IBAN, $list[0]['bank']['iban']);              // the partner needs it to transfer

        $id = $r['id'];
        $this->par()->postJson("/api/v1/app/partner/finance/withdrawals/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'awaiting_payment');
        $this->par()->postJson("/api/v1/app/partner/finance/withdrawals/{$id}/pay", ['reference' => 'TRX-1'])->assertStatus(422); // proof required
        $this->par()->postJson("/api/v1/app/partner/finance/withdrawals/{$id}/pay", ['reference' => 'TRX-1', 'proof' => self::$SIG])
            ->assertOk()->assertJsonPath('data.status', 'paid_awaiting_ack');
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
        $this->par()->postJson("/api/v1/app/partner/finance/withdrawals/{$id}/approve")->assertOk();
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
        @mkdir(storage_path('app/previews'), 0777, true);
        file_put_contents(storage_path('app/previews/payout-receipt-cash.pdf'), $pdf->getContent());
        $this->assertSame('%PDF', substr($this->par()->get("/api/v1/app/partner/finance/withdrawals/{$id}/receipt.pdf")->assertOk()->getContent(), 0, 4));

        $this->expectException(\RuntimeException::class);                     // a completed receipt is locked
        PartnerSettlementRequest::query()->findOrFail($id)->update(['amount' => 1]);
    }

    public function test_minimum_is_the_partners_setting_and_others_cannot_reach_its_requests(): void
    {
        $this->par()->putJson('/api/v1/app/partner/finance/withdrawal-settings', ['min_withdrawal' => 150])->assertOk();
        $this->earn(150);                                                     // due 120 < 150
        $this->ask()->assertStatus(422);
        $this->earn(100);                                                     // due 200
        $id = $this->ask()->assertCreated()->json('data.id');

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/app/partner/finance/withdrawals')->assertForbidden();
        $this->postJson("/api/v1/app/partner/finance/withdrawals/{$id}/approve")->assertForbidden();
        $this->get("/api/v1/app/partner/finance/withdrawals/{$id}/receipt.pdf")->assertForbidden();
    }
}
