<?php

namespace Tests\Feature\Api;

use App\Models\Order;
use App\Models\PartnerAccount;
use App\Models\PlatformControl;
use App\Models\User;
use App\Services\Partners\PartnerOnlineOrderService;
use App\Services\Partners\PartnerOrderCouponService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\PartnerOnlineFixture;
use Tests\TestCase;

/**
 * Final release: ZAD Sync's commission reversed on online returns, partner store coupons on orders (90 / 80 / 6 / 84),
 * the 15-minute hold, the finance V2 flag, the tax calculator, reconciliation / closings / lock, statement import,
 * the archive ZIP, and partner isolation.
 */
class PartnerFinalReleaseTest extends TestCase
{
    use PartnerOnlineFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPartnerFixture();
    }

    private function partner(): PartnerAccount
    {
        return PartnerAccount::query()->firstOrFail();
    }

    private function controls(array $values): void
    {
        PlatformControl::query()->updateOrCreate(['section' => 'partners'], ['value' => $values]);
        PlatformControl::forgetCachedValues();
    }

    private function paidOnline(int $pid, int $qty): Order
    {
        $order = $this->order([[$this->window($pid), $qty]]);
        $order->update(['payment_status' => Order::PAYMENT_PAID]);
        $order->forceFill(['status' => Order::STATUS_DELIVERED, 'delivered_at' => now()])->save();

        return $order->fresh();
    }

    private function saleItem(Order $order): object
    {
        return DB::table('partner_sale_items')->where('partner_sale_id', DB::table('partner_sales')->where('order_id', $order->id)->value('id'))->first();
    }

    private function returnLine(object $item, int $qty, string $key)
    {
        return $this->par()->postJson("/api/v1/app/partner/sales/{$item->partner_sale_id}/returns", [
            'items' => [['sale_item_id' => $item->id, 'qty' => $qty, 'condition' => 'resellable']],
            'reason' => 'إرجاع العميل', 'refund_method' => 'card', 'idempotency_key' => $key,
        ]);
    }

    // Decision 1: ZAD Sync's commission comes back on the returned part, from the original values, once.
    public function test_online_return_reverses_zad_commission_proportionally_and_only_once(): void
    {
        $cake = $this->product('كيكة', 100, 5);
        $this->publish([$cake])->assertOk();
        $order = $this->paidOnline($cake, 2);
        $item = $this->saleItem($order);
        $this->assertEqualsWithDelta(12, $item->zad_commission, 0.001);

        $this->returnLine($item, 1, 'r-1')->assertCreated();
        $this->returnLine($item, 1, 'r-1')->assertSuccessful();                 // same submit again: no second note
        $this->assertEqualsWithDelta(6, DB::table('partner_return_items')->sum('zad_commission'), 0.001);
        $this->assertEqualsWithDelta(6, $this->par()->getJson('/api/v1/app/partner/finance/summary')->json('data.totals.zad_commission'), 0.001);

        $this->returnLine($item, 1, 'r-2')->assertCreated();
        $this->returnLine($item, 1, 'r-3')->assertStatus(422);                  // nothing left to return
        $this->assertEqualsWithDelta(12, DB::table('partner_return_items')->sum('zad_commission'), 0.001);
        $this->assertEqualsWithDelta(0, $this->par()->getJson('/api/v1/app/partner/finance/summary')->json('data.totals.zad_commission'), 0.001);
        $this->assertEqualsWithDelta(12, $this->par()->getJson('/api/v1/app/partner/finance/wallet')->json('data.zad_commission_reversed'), 0.001);
    }

    public function test_cancelled_order_credit_note_does_not_reverse_zad_a_second_time(): void
    {
        $cake = $this->product('كيكة', 100, 3);
        $this->publish([$cake])->assertOk();
        $order = $this->order([[$this->window($cake), 1]]);
        $order->update(['payment_status' => Order::PAYMENT_PAID]);
        $order->update(['status' => Order::STATUS_CANCELLED]);
        $this->assertSame(1, DB::table('partner_returns')->count());
        $this->assertEqualsWithDelta(0, DB::table('partner_return_items')->sum('zad_commission'), 0.001); // the order's own reversal covers it
    }

    // Decision 2: the partner's store coupon on a real order: 100 → customer 90, family 80, ZAD 6, wallet 84.
    public function test_partner_coupon_on_order_comes_from_partner_margin_only(): void
    {
        config()->set('settlements.automatic_release_enabled', false);
        $p = $this->partner();
        $p->forceFill(['partner_commission_rate' => 20, 'zad_commission_rate' => 6])->save();
        $cake = $this->product('كيكة', 100, 5);
        $this->publish([$cake])->assertOk();
        DB::table('partner_store_coupons')->insert(['partner_account_id' => $p->id, 'store_id' => $this->store()->id, 'code' => 'SAVE10',
            'name' => 'خصم', 'discount_type' => 'fixed', 'discount_value' => 10, 'min_order_halalas' => 10000, 'per_customer_limit' => 5,
            'status' => 'approved', 'created_at' => now(), 'updated_at' => now()]);

        $order = $this->order([[$this->window($cake), 1]]);
        $order->forceFill(['contact_phone' => '0551112233'])->save();
        DB::transaction(fn () => app(PartnerOrderCouponService::class)->apply(Order::query()->lockForUpdate()->findOrFail($order->id), 'save10'));
        $order->refresh();
        $this->assertEqualsWithDelta(10, $order->discount, 0.001);
        $this->assertEqualsWithDelta(90, $order->total, 0.001);
        $this->assertSame('reserved', DB::table('partner_store_coupon_usages')->value('status'));

        $order->update(['payment_status' => Order::PAYMENT_PAID]);
        $order->update(['payment_status' => Order::PAYMENT_PENDING]);
        $order->update(['payment_status' => Order::PAYMENT_PAID]);                 // replayed callback
        $this->assertSame('redeemed', DB::table('partner_store_coupon_usages')->value('status'));
        $this->assertSame(1, (int) DB::table('partner_store_coupons')->value('used_count'));
        $line = $this->saleItem($order);
        $this->assertEqualsWithDelta(80, $line->family_amount, 0.001);           // the family's due never moves
        $this->assertEqualsWithDelta(6, $line->zad_commission, 0.001);           // 6% before the coupon

        $order->forceFill(['status' => Order::STATUS_DELIVERED, 'delivered_at' => now()])->save();
        app(\App\Services\OrderSettlementService::class)->prepare($order->fresh());
        $s = DB::table('order_settlements')->where('order_id', $order->id)->first();
        $this->assertEqualsWithDelta(6, $s->family_commission, 0.001);
        $this->assertEqualsWithDelta(84, $s->family_net, 0.001);
        $this->assertEqualsWithDelta(84, $this->par()->getJson('/api/v1/app/partner/finance/wallet')->json('data.credited_to_wallet'), 0.001);

        // A failed second order gives its held use back.
        $o2 = $this->order([[$this->window($cake), 1]]);
        DB::transaction(fn () => app(PartnerOrderCouponService::class)->apply(Order::query()->lockForUpdate()->findOrFail($o2->id), 'SAVE10'));
        $o2->update(['payment_status' => Order::PAYMENT_FAILED]);
        $this->assertSame('released', DB::table('partner_store_coupon_usages')->where('order_ref', 'order-'.$o2->id)->value('status'));
    }

    // Decision 3: 15 minutes by default, owner-controlled; a payment in progress keeps its hold.
    public function test_unpaid_hold_is_released_after_15_minutes_unless_payment_is_in_progress(): void
    {
        $cake = $this->product('كيكة', 10, 5);
        $this->publish([$cake])->assertOk();
        $a = $this->order([[$this->window($cake), 2]]);
        $b = $this->order([[$this->window($cake), 1]]);
        $this->travel(16)->minutes();
        DB::table('zad_payment_attempts')->insert(['order_id' => $b->id, 'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
            'status' => 'created', 'amount_halalas' => 1000, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(1, app(PartnerOnlineOrderService::class)->releaseStale());
        $this->assertSame(1, (int) $this->fp($cake)->reserved);                  // b keeps its unit
        $this->controls(['reservationHoldMinutes' => 60]);
        $c = $this->order([[$this->window($cake), 1]]);
        $this->travel(20)->minutes();
        app(PartnerOnlineOrderService::class)->releaseStale();
        $this->assertSame('reserved', DB::table('partner_online_reservations')->where('order_id', $c->id)->value('status'));
    }

    public function test_finance_v2_flag_off_blocks_the_new_features(): void
    {
        $cake = $this->product('كيكة', 10, 5);
        $this->controls(['financeV2Enabled' => false]);
        $this->publish([$cake])->assertForbidden();
        $this->par()->getJson('/api/v1/app/partner/accounting/tax')->assertForbidden();
        $this->par()->getJson('/api/v1/app/partner/online-products')->assertOk();   // reading stays
        // The flag never stops what partners already had: cashier sales and settling with families keep working.
        $this->sell($cake, 1);
        $this->par()->postJson('/api/v1/app/partner/finance/settle', ['family_ids' => [$this->familyId]])->assertCreated();
        $this->controls(['financeV2Enabled' => true]);
        $this->publish([$cake])->assertOk();
    }

    // P2: rolling 12 months, on supplies not profit, per family, with alerts and the owner's thresholds.
    public function test_tax_calculator_totals_and_per_family_indicator(): void
    {
        $cake = $this->product('كيكة', 100, 5);
        $this->publish([$cake])->assertOk();
        $this->paidOnline($cake, 1);
        $this->sell($cake, 1);
        $this->controls(['taxRegistrationThreshold' => 250, 'taxVoluntaryThreshold' => 100, 'taxAlertPercent' => 80]);
        $c = $this->par()->getJson('/api/v1/app/partner/accounting/tax')->assertOk()->json('data');
        $t = $c['totals'];
        $this->assertEqualsWithDelta(200, $t['total_sales'], 0.001);
        $this->assertEqualsWithDelta(100, $t['pos_sales'], 0.001);
        $this->assertEqualsWithDelta(100, $t['cash_sales'], 0.001);
        $this->assertEqualsWithDelta(100, $t['online_sales'], 0.001);
        $this->assertEqualsWithDelta(40, $t['partner_commission'], 0.001);
        $this->assertEqualsWithDelta(6, $t['zad_commission'], 0.001);
        $this->assertEqualsWithDelta(160, $t['families_due'], 0.001);
        $this->assertEqualsWithDelta(34, $t['partner_net'], 0.001);
        $f = $c['families'][0];
        $this->assertEqualsWithDelta(200, $f['supplies'], 0.001);
        $this->assertSame('approaching_mandatory', $f['level']);
        $this->assertTrue($f['alert']);
        $this->par()->postJson('/api/v1/app/partner/accounting/tax/estimates', ['family_id' => $this->familyId, 'kind' => 'expected',
            'label' => 'طلبية مدرسة', 'amount' => 60, 'month' => now()->format('Y-m')])->assertCreated();
        $f = $this->par()->getJson('/api/v1/app/partner/accounting/tax')->json('data.families.0');
        $this->assertSame('mandatory_expected', $f['level']);
        $csv = $this->par()->get('/api/v1/app/partner/accounting/tax?format=csv')->assertOk()->getContent();
        $this->assertStringContainsString('مطبخ أم محمد', $csv);
    }

    // P3: reconciliation, day close with a cash difference, no double close, month lock, documented adjustment.
    public function test_reconcile_close_lock_and_adjust(): void
    {
        $cake = $this->product('كيكة', 100, 5);
        $this->sell($cake, 1);
        $rec = $this->par()->getJson('/api/v1/app/partner/accounting/reconcile?from='.now()->toDateString().'&to='.now()->toDateString())->assertOk()->json('data');
        $this->assertEqualsWithDelta(100, $rec['books']['cash'], 0.001);
        $this->assertEqualsWithDelta(100, $rec['totals']['collected_on_behalf'], 0.001);
        $this->assertTrue($rec['checks']['ok']);

        $day = now()->toDateString();
        $this->par()->postJson('/api/v1/app/partner/accounting/closings', ['kind' => 'day', 'date' => $day])->assertStatus(422); // not over yet
        $this->travel(1)->days();
        $c = $this->par()->postJson('/api/v1/app/partner/accounting/closings', ['kind' => 'day', 'date' => $day, 'counted_cash' => 90])->assertCreated()->json('data');
        $this->assertEqualsWithDelta(-10, $c['diff_cash'], 0.001);
        $this->assertSame(64, strlen($c['hash']));
        $this->par()->postJson('/api/v1/app/partner/accounting/closings', ['kind' => 'day', 'date' => $day])->assertStatus(422);
        $this->par()->postJson('/api/v1/app/partner/accounting/adjustments', ['closing_id' => $c['id'], 'kind' => 'cash_shortage',
            'amount' => -10, 'reason' => 'نقص في الصندوق بعد العد'])->assertCreated();

        $month = now()->subDay()->format('Y-m-d');
        $this->travel(40)->days();
        $this->par()->postJson('/api/v1/app/partner/accounting/closings', ['kind' => 'month', 'date' => $month])->assertCreated();
        $item = \App\Models\PartnerSaleItem::query()->firstOrFail();
        $this->expectException(\RuntimeException::class);
        $item->update(['name' => 'تعديل بعد الإغلاق']);
    }

    public function test_statement_import_matches_card_day_totals(): void
    {
        $cake = $this->product('كيكة', 50, 5);
        $this->par()->postJson('/api/v1/app/partner/sales', ['family_id' => $this->familyId, 'items' => [['product_id' => $cake, 'qty' => 1]], 'payment_method' => 'card'])->assertCreated();
        $csv = "date,amount,reference\n".now()->toDateString().",50.00,MADA-1\n".now()->toDateString().",999,X";
        $r = $this->par()->postJson('/api/v1/app/partner/accounting/statements/import', ['csv' => $csv, 'source' => 'البنك'])->assertOk()->json('data');
        $this->assertSame(2, $r['rows']);
        $this->assertSame(1, $r['matched']);
        $this->assertEqualsWithDelta(999, $r['unmatched'][0]['amount'], 0.001);
    }

    // P4: the ZIP is built on request from the records, logged, and nothing is deleted.
    public function test_archive_zip_on_request(): void
    {
        $cake = $this->product('كيكة', 100, 5);
        $this->sell($cake, 1);
        $res = $this->par()->postJson('/api/v1/app/partner/accounting/archive/download', ['scope' => 'month', 'month' => now()->format('Y-m')])->assertOk();
        $path = $res->baseResponse->getFile()->getPathname();
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path));
        $names = collect(range(0, $zip->numFiles - 1))->map(fn ($i) => $zip->getNameIndex($i));
        $dir = $names->first(fn ($n) => str_starts_with($n, '01-الأسر/مطبخ أم محمد - ') && str_ends_with($n, '/المبيعات.xlsx'));
        $this->assertNotNull($dir, 'family folder named after the family and its agency contract');
        $this->assertTrue($names->contains(fn ($n) => str_starts_with($n, '01-الأسر/') && str_contains($n, '/العقد-') && str_ends_with($n, '.pdf')));
        $this->assertTrue($names->contains(fn ($n) => str_starts_with($n, '01-الأسر/') && str_ends_with($n, '/الفواتير-والإيصالات.pdf')));
        $this->assertTrue($names->contains('04-التقارير/حاسبة-الضريبة.xlsx'));
        $this->assertTrue($names->contains('00-الملخص/ملخص-الشريك.xlsx'));
        $tmp = tempnam(sys_get_temp_dir(), 'x').'.xlsx';
        file_put_contents($tmp, $zip->getFromName($dir));
        $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp);
        $this->assertSame(['المبيعات', 'المرتجعات'], $book->getSheetNames());
        $this->assertSame('كيكة', $book->getSheet(0)->getCell('G2')->getValue());
        $this->assertEqualsWithDelta(100, $book->getSheet(0)->getCell('J2')->getValue(), 0.001);
        $zip->close();
        $this->assertSame(1, DB::table('partner_archive_exports')->count());
        $this->assertSame(1, DB::table('partner_sales')->count());               // downloading deletes nothing
        $this->assertCount(1, $this->par()->getJson('/api/v1/app/partner/accounting/archive')->assertOk()->json('data.exports'));
    }

    public function test_other_users_cannot_reach_a_partners_accounting(): void
    {
        $stranger = User::factory()->create();
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($stranger);
        $this->getJson('/api/v1/app/partner/accounting/tax')->assertForbidden();
        $this->postJson('/api/v1/app/partner/accounting/archive/download', ['scope' => 'month'])->assertForbidden();
        $this->getJson('/api/v1/app/partner/accounting/closings')->assertForbidden();
    }

    public function test_tax_report_is_a_real_xlsx_workbook(): void
    {
        $cake = $this->product('كيكة', 100, 5);
        $this->sell($cake, 1);
        $res = $this->par()->get('/api/v1/app/partner/accounting/tax?format=xlsx')->assertOk();
        $this->assertStringContainsString('spreadsheetml', $res->headers->get('Content-Type'));
        $tmp = tempnam(sys_get_temp_dir(), 'x').'.xlsx';
        file_put_contents($tmp, $res->getContent());
        $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp);
        $this->assertSame(['الملخص', 'الأسر', 'الشريك'], $book->getSheetNames());
        $this->assertTrue($book->getSheet(0)->getRightToLeft());
        $this->assertSame('إجمالي المبيعات', $book->getSheet(0)->getCell('A2')->getValue());
        $this->assertEqualsWithDelta(100, $book->getSheet(0)->getCell('B2')->getValue(), 0.001);
    }

    private function member(string $email, string $role): User
    {
        $this->par()->postJson('/api/v1/app/partner/finance/members', ['email' => $email, 'role' => $role])->assertCreated();
        $u = User::factory()->create(['email' => $email]);
        app(\App\Services\Partners\PartnerAccess::class)->acceptFor($u);

        return $u;
    }

    private function as(User $u): self
    {
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => '']);
        Sanctum::actingAs($u);

        return $this;
    }

    // Accountant: reads and accounting writes; auditor: reads only; both see only their partner; revocation is immediate.
    public function test_accountant_and_auditor_permissions_are_enforced_by_the_backend(): void
    {
        $cake = $this->product('كيكة', 100, 5);
        $this->sell($cake, 1);
        $acc = $this->member('acc@example.com', 'accountant');
        $aud = $this->member('aud@example.com', 'auditor');

        $this->as($acc)->getJson('/api/v1/app/partner/finance/access')->assertOk()->assertJsonPath('data.role', 'accountant');
        $this->as($acc)->getJson('/api/v1/app/partner/accounting/tax')->assertOk();
        $this->as($acc)->getJson('/api/v1/app/partner/finance/summary')->assertOk();
        $this->as($acc)->getJson('/api/v1/app/partner/finance/wallet')->assertOk();
        $this->as($acc)->postJson('/api/v1/app/partner/accounting/adjustments', ['kind' => 'correction', 'amount' => 5, 'reason' => 'تصحيح موثق للعد'])->assertCreated();
        $this->as($acc)->postJson('/api/v1/app/partner/finance/settle', ['family_ids' => [$this->familyId]])->assertForbidden(); // owner's decision
        $this->as($acc)->getJson('/api/v1/app/partner/families')->assertForbidden();                                       // not a finance page
        $this->as($acc)->getJson('/api/v1/app/partner/finance/members')->assertForbidden();

        $this->as($aud)->getJson('/api/v1/app/partner/accounting/closings')->assertOk();
        $this->as($aud)->postJson('/api/v1/app/partner/accounting/archive/download', ['scope' => 'month', 'month' => now()->format('Y-m')])->assertOk();
        $this->as($aud)->postJson('/api/v1/app/partner/accounting/adjustments', ['kind' => 'correction', 'amount' => 5, 'reason' => 'محاولة تعديل'])
            ->assertForbidden();
        $this->as($aud)->postJson('/api/v1/app/partner/accounting/tax/estimates', ['kind' => 'expected', 'label' => 'x', 'amount' => 1, 'month' => now()->format('Y-m')])
            ->assertForbidden();

        $id = DB::table('partner_members')->where('email', 'aud@example.com')->value('id');
        $this->par()->deleteJson("/api/v1/app/partner/finance/members/{$id}")->assertOk();
        $this->as($aud)->getJson('/api/v1/app/partner/accounting/closings')->assertForbidden();
        $this->assertSame('revoked', DB::table('partner_members')->where('id', $id)->value('status'));  // kept, not deleted
        $this->assertSame(2, DB::table('partner_finance_audits')->where('action', 'member.added')->count());
    }

    // The partner's closing of a real cashier shift (by its id, from the existing shift system).
    public function test_shift_closing_uses_the_cashier_shift_id(): void
    {
        $cake = $this->product('كيكة', 100, 5);
        $this->sell($cake, 1);
        $this->sell($cake, 1);
        $shift = \App\Models\CashierShift::query()->create(['store_id' => $this->store()->id, 'staff_name' => 'سارة',
            'opening_cash' => 0, 'opened_at' => now()->subHour()]);
        DB::table('partner_sales')->where('id', DB::table('partner_sales')->min('id'))->update(['cashier_shift_id' => $shift->id]);
        $this->par()->postJson('/api/v1/app/partner/accounting/closings', ['kind' => 'shift', 'shift_id' => $shift->id])->assertStatus(422); // still open
        $shift->update(['closed_at' => now()->addMinute()]);
        $c = $this->par()->postJson('/api/v1/app/partner/accounting/closings', ['kind' => 'shift', 'shift_id' => $shift->id, 'counted_cash' => 100])
            ->assertCreated()->json('data');
        $this->assertSame($shift->id, $c['shift_id']);
        $this->assertSame('سارة', $c['cashier']);
        $this->assertEqualsWithDelta(100, $c['reconciliation']['books']['cash'], 0.001);   // only that shift's sale, not both
        $this->assertEqualsWithDelta(0, $c['diff_cash'], 0.001);
        $this->par()->postJson('/api/v1/app/partner/accounting/closings', ['kind' => 'shift', 'shift_id' => $shift->id])->assertStatus(422);
        $this->assertTrue(collect($this->par()->getJson('/api/v1/app/partner/accounting/closings')->json('data.shifts'))->firstWhere('id', $shift->id)['partner_closed']);
        $this->par()->postJson('/api/v1/app/partner/accounting/closings', ['kind' => 'shift', 'shift_id' => 999999])->assertNotFound();
    }
}
