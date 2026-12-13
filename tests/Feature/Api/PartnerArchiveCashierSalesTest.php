<?php

namespace Tests\Feature\Api;

use App\Models\PartnerAccount;
use App\Models\PartnerSale;
use App\Models\SaleReceipt;
use App\Models\User;
use App\Services\Partners\PartnerArchiveService;
use App\Services\SaleReceiptService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\PartnerOnlineFixture;
use Tests\TestCase;

/**
 * The partner's financial archive (built in the background, every source, real PDFs, kept on disk for a limited
 * time) and the family-products cashier's merged receipts, company invoices and customer extras.
 */
final class PartnerArchiveCashierSalesTest extends TestCase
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

    /** @return array<int, string> */
    private function zipNames(string $bytes): array
    {
        $path = tempnam(sys_get_temp_dir(), 'z');
        file_put_contents($path, $bytes);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path) === true);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[$zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }
        $zip->close();

        return $names;
    }

    private function buildArchive(string $scope = 'year'): array
    {
        $job = $this->par()->postJson('/api/v1/app/partner/accounting/archive/jobs', ['scope' => $scope])->assertStatus(202)->json('data');
        $this->assertSame('queued', $job['status']);
        $this->assertSame(1, app(PartnerArchiveService::class)->work(1));
        $ready = $this->par()->getJson("/api/v1/app/partner/accounting/archive/jobs/{$job['id']}")->assertOk()->json('data');
        $this->assertSame('ready', $ready['status'], (string) DB::table('partner_archive_jobs')->value('error'));
        $this->assertSame(100, $ready['progress']);
        $this->assertNull($this->par()->getJson("/api/v1/app/partner/accounting/archive/jobs/{$job['id']}/link")->assertOk()->json('data.url'));
        $res = $this->par()->get("/api/v1/app/partner/accounting/archive/jobs/{$job['id']}/file")->assertOk();

        return [$ready, $this->zipNames($res->streamedContent())];
    }

    public function test_year_archive_has_this_month_every_source_and_real_pdfs(): void
    {
        $cake = $this->product('كيكة', 100, 5);
        $this->par()->postJson('/api/v1/app/partner/sales', [
            'family_id' => $this->familyId, 'items' => [['product_id' => $cake, 'qty' => 2]], 'payment_method' => 'cash',
            'customer_name' => 'سارة', 'customer_phone' => '0551112233',
        ])->assertCreated();
        // The partner's own cashier sale («بيع سريع») must be in the archive too.
        app(SaleReceiptService::class)->issueQuickSale($this->store(), [['name' => 'قهوة', 'unit_price' => 10.0, 'quantity' => 2]], 'cash', 'pos', null);

        [$job, $files] = $this->buildArchive('year');
        $names = array_keys($files);
        $family = collect($names)->first(fn ($n) => str_starts_with($n, '01-الأسر/مطبخ أم محمد - AG-'));
        $this->assertNotNull($family, implode("\n", $names));
        $dir = substr($family, 0, strrpos($family, '/') + 1);
        foreach (['الفواتير-والإيصالات.pdf', 'المبيعات.xlsx'] as $f) {
            $this->assertArrayHasKey($dir.$f, $files, implode("\n", $names));
        }
        $this->assertTrue(collect($names)->contains(fn ($n) => str_starts_with($n, $dir.'العقد-') && str_ends_with($n, '.pdf')));
        $this->assertStringStartsWith('%PDF', $files[$dir.'الفواتير-والإيصالات.pdf']);
        $this->assertStringStartsWith('%PDF', $files['02-مبيعات-الشريك/فواتير-الكاشير.pdf']);
        $this->assertArrayHasKey('02-مبيعات-الشريك/المبيعات.xlsx', $files);
        $this->assertArrayHasKey('00-الملخص/ملخص-الشريك.pdf', $files);
        $this->assertArrayHasKey('04-التقارير/المطابقة.json', $files);
        $rec = json_decode($files['04-التقارير/المطابقة.json'], true);
        $this->assertSame([], $rec['sequence_gaps']);
        $this->assertTrue($rec['checks']['ok']);

        // The manifest proves every file: its SHA-256 matches.
        $manifest = json_decode($files['الفهرس.json'], true);
        foreach ($manifest['files'] as $name => $sha) {
            $this->assertSame($sha, hash('sha256', $files[$name]), $name);
        }
        // The summary workbook carries this month's sale for the family.
        $tmp = tempnam(sys_get_temp_dir(), 'x').'.xlsx';
        file_put_contents($tmp, $files['00-الملخص/ملخص-الشريك.xlsx']);
        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp)->getSheet(0);
        $this->assertSame('مطبخ أم محمد', $sheet->getCell('A2')->getValue());
        $this->assertSame(1, (int) $sheet->getCell('E2')->getValue());
        $this->assertEqualsWithDelta(200, $sheet->getCell('F2')->getValue(), 0.001);

        $this->assertSame(1, (int) DB::table('partner_archive_jobs')->value('download_count'));
        $this->assertSame(1, DB::table('partner_archive_exports')->count());
        $this->assertNotNull(DB::table('in_app_notifications')->where('title', 'أرشيفك المالي جاهز')->first());
        $this->assertSame(1, PartnerSale::query()->count()); // building and downloading delete nothing
    }

    public function test_period_is_the_calendar_period_up_to_now(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-13 10:00', 'Asia/Riyadh'));
        $svc = app(PartnerArchiveService::class);
        [$f, $t] = $svc->range('year', null);
        $this->assertSame('2026-01-01', $f->toDateString());
        $this->assertSame('2026-12-13', $t->toDateString());
        [$f, $t] = $svc->range('quarter', '2026-11');
        $this->assertSame(['2026-10-01', '2026-12-13'], [$f->toDateString(), $t->toDateString()]);
        [$f, $t] = $svc->previousQuarter();
        $this->assertSame(['2026-07-01', '2026-09-30'], [$f->toDateString(), $t->toDateString()]);
    }

    public function test_merged_receipt_is_one_receipt_over_family_invoices_returns_in_window_and_never_archived(): void
    {
        $cake = $this->product('كيكة', 100, 5);
        [$fid2, $token2] = $this->secondFamily();
        $sweet = $this->productFor($token2, 'بسبوسة', 30, 5);
        $m = $this->par()->postJson('/api/v1/app/partner/merged-sales', [
            'items' => [['product_id' => $cake, 'qty' => 1], ['product_id' => $sweet, 'qty' => 2]], 'payment_method' => 'card',
            'customer_phone' => '0551112233',
        ])->assertCreated()->json('data');
        $this->assertStringStartsWith('MR-', $m['number']);
        $this->assertCount(2, $m['invoices']);
        $this->assertEqualsWithDelta(160, $m['total'], 0.001);
        $this->assertStringContainsString('wa.me/966551112233', $m['whatsapp']['url']);
        // The customer gets the PDF itself, not a page with buttons.
        $this->assertStringContainsString(rawurlencode('/mr/'), $m['whatsapp']['url']);
        $this->assertStringContainsString(rawurlencode('/pdf'), $m['whatsapp']['url']);
        $this->assertSame(2, PartnerSale::query()->whereNotNull('merged_receipt_id')->count());

        $token = DB::table('partner_merged_receipts')->value('public_token');
        // The customer gets one receipt: every product in one list and one total; the families' invoices only as reference.
        $this->assertSame(['كيكة', 'بسبوسة'], array_column($m['lines'], 'name'));
        $this->get('/mr/'.$token)->assertOk()->assertSee('ليس فاتورة ضريبية')->assertSee('إيصال العميل')
            ->assertSeeInOrder(['كيكة', 'بسبوسة', 'الإجمالي', '160.00', 'مرجع الفواتير الرسمية']);
        $this->get('/mr/'.$token.'/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');

        // Looked up again later by its number (another employee, the paper lost).
        $shown = $this->par()->getJson('/api/v1/app/partner/merged/'.$m['number'])->assertOk()->json('data');
        $this->assertTrue($shown['can_return']);
        $sweetLine = collect($shown['invoices'])->firstWhere('family_id', $fid2)['returnable'][0];
        $notes = $this->par()->postJson("/api/v1/app/partner/merged/{$m['id']}/returns", [
            'items' => [['sale_item_id' => $sweetLine['sale_item_id'], 'qty' => 1, 'condition' => 'resellable']],
            'reason' => 'العميل غيّر رأيه', 'refund_method' => 'card',
        ])->assertCreated()->json('data.credit_notes');
        $this->assertCount(1, $notes);
        $this->assertSame($fid2, $notes[0]['family_id']); // the credit note is on the family's own invoice
        $this->assertSame(1, DB::table('partner_returns')->count());

        $this->travel(21)->minutes();
        $this->par()->postJson("/api/v1/app/partner/merged/{$m['id']}/returns", [
            'items' => [['sale_item_id' => $sweetLine['sale_item_id'], 'qty' => 1, 'condition' => 'resellable']],
            'reason' => 'العميل غيّر رأيه', 'refund_method' => 'card',
        ])->assertStatus(422);

        [, $files] = $this->buildArchive('month');
        foreach ($files as $name => $content) {
            $this->assertStringNotContainsString('MR-', $name);
        }
        $this->assertCount(2, collect(array_keys($files))->filter(fn ($n) => str_ends_with($n, '/الفواتير-والإيصالات.pdf')));
    }

    public function test_company_invoice_needs_the_partner_vat_number_and_records_a_supply_by_each_family(): void
    {
        $cake = $this->product('كيكة', 100, 5);
        $body = ['items' => [['product_id' => $cake, 'qty' => 2]], 'payment_method' => 'transfer',
            'customer_name' => 'شركة الأفق', 'customer_vat_number' => '311111111100003'];
        $this->par()->postJson('/api/v1/app/partner/company-sales', $body)->assertStatus(422);
        $this->assertFalse($this->par()->getJson('/api/v1/app/partner/sellable')->json('meta.company_invoice'));

        $this->store()->forceFill(['vat_number' => '300000000000003', 'tax_trade_name' => 'مؤسسة بيت عبير'])->save();
        $this->assertTrue($this->par()->getJson('/api/v1/app/partner/sellable')->json('meta.company_invoice'));
        $r = $this->par()->postJson('/api/v1/app/partner/company-sales', $body)->assertCreated()->json('data');
        $receipt = SaleReceipt::query()->latest('id')->firstOrFail();
        $this->assertSame('شركة الأفق', $receipt->customer_name);
        $this->assertSame('311111111100003', $receipt->customer_vat_number);
        $this->assertSame('300000000000003', $receipt->seller_vat_number);
        $this->assertEqualsWithDelta(30, (float) $receipt->vat_amount, 0.001); // 15% on 200, in the partner's name
        $this->assertEqualsWithDelta(230, (float) $receipt->total, 0.001);
        $sale = PartnerSale::query()->firstOrFail();
        $this->assertSame('supply_to_partner', $sale->sale_kind);
        $this->assertSame($receipt->id, (int) $sale->resale_receipt_id);
        $this->assertSame($this->partner()->legal_name, $sale->customer_name);
        $this->assertCount(1, $r['family_invoices']);
        $this->assertSame(3, (int) DB::table('partner_family_products')->where('id', $cake)->value('stock'));
    }

    public function test_quarterly_archive_is_queued_once_notified_followed_up_and_its_file_expires(): void
    {
        $cake = $this->product('كيكة', 100, 5);
        $this->sell($cake, 1);
        $svc = app(PartnerArchiveService::class);
        $nextQuarter = now()->timezone('Asia/Riyadh')->startOfMonth()->addMonthsNoOverflow(3);
        $this->assertSame(1, $svc->queueQuarterly($nextQuarter));
        $this->assertSame(0, $svc->queueQuarterly($nextQuarter));
        $this->assertSame(1, $svc->work(1));
        $job = DB::table('partner_archive_jobs')->first();
        $this->assertTrue((bool) $job->auto);
        $this->assertSame('ready', $job->status);
        $this->assertNotNull(DB::table('in_app_notifications')->where('title', 'أرشيفك المالي للربع جاهز')->first());
        $this->assertTrue($this->par()->getJson('/api/v1/app/partner/accounting/archive')->assertOk()->json('data.reminder'));

        $owner = User::factory()->create();
        $owner->forceFill(['is_platform_owner' => true])->save();
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($owner);
        $list = $this->getJson('/api/admin/partners/archives?from='.$job->from)->assertOk()->json('data');
        $this->assertSame(1, $list['total']);
        $this->assertSame(0, $list['downloaded']);

        $this->assertTrue(\Illuminate\Support\Facades\Storage::disk('local')->exists($job->path));
        $this->travel(184)->days();
        $this->assertSame(1, $svc->expire());
        $this->assertSame('expired', DB::table('partner_archive_jobs')->value('status'));
        $this->assertFalse(\Illuminate\Support\Facades\Storage::disk('local')->exists($job->path));
        $this->assertSame(1, PartnerSale::query()->count()); // only the file goes; the records stay
    }

    public function test_cashier_sale_carries_the_customer_and_offers_whatsapp(): void
    {
        $cake = $this->product('كيكة', 50, 5);
        $data = $this->par()->postJson('/api/v1/app/partner/sales', [
            'family_id' => $this->familyId, 'items' => [['product_id' => $cake, 'qty' => 1]], 'payment_method' => 'cash',
            'customer_phone' => '0551112233', 'customer_name' => 'مؤسسة النور', 'customer_vat_number' => '311111111100003',
        ])->assertCreated()->json('data');
        $this->assertStringContainsString('wa.me/966551112233', $data['whatsapp']['url']);
        $this->assertSame('مؤسسة النور', $data['customer_name']);
        $sale = PartnerSale::query()->firstOrFail();
        $this->assertSame('966551112233', $sale->customer_phone);
        $this->assertStringContainsString(rawurlencode('/a/'.$sale->public_token.'/pdf'), $data['whatsapp']['url']);
        $this->get('/a/'.$sale->public_token)->assertOk()->assertSee('مؤسسة النور')->assertSee('311111111100003')
            ->assertDontSee('تنزيل PDF')->assertDontSee('wa.me');
        $this->par()->postJson('/api/v1/app/partner/sales', [
            'family_id' => $this->familyId, 'items' => [['product_id' => $cake, 'qty' => 1]], 'payment_method' => 'cash',
            'customer_vat_number' => '123',
        ])->assertStatus(422);
    }

    /** Not a speed limit, a measurement: CI prints how long 1,500 invoices take, to size the background worker. */
    public function test_archive_builds_one_thousand_five_hundred_invoices_and_reports_its_speed(): void
    {
        $cake = $this->product('كيكة', 25, 5);
        $this->sell($cake, 1);
        $base = (array) DB::table('partner_sales')->first();
        $item = (array) DB::table('partner_sale_items')->first();
        $now = now();
        for ($chunk = 0; $chunk < 15; $chunk++) {
            $rows = [];
            for ($k = 1; $k <= 100; $k++) {
                $seq = $chunk * 100 + $k + 1;
                $rows[] = array_merge($base, ['id' => null, 'sequence' => $seq, 'invoice_number' => sprintf('AGI-%d-%06d', $base['partner_account_id'], $seq),
                    'public_token' => \Illuminate\Support\Str::random(40), 'created_at' => $now, 'updated_at' => $now]);
            }
            foreach ($rows as &$r) {
                unset($r['id']);
            }
            DB::table('partner_sales')->insert($rows);
        }
        $items = [];
        foreach (DB::table('partner_sales')->where('id', '!=', $base['id'])->pluck('id') as $sid) {
            $x = $item;
            unset($x['id']);
            $items[] = array_merge($x, ['partner_sale_id' => $sid]);
            if (count($items) === 500) {
                DB::table('partner_sale_items')->insert($items);
                $items = [];
            }
        }
        if ($items) {
            DB::table('partner_sale_items')->insert($items);
        }
        $this->assertSame(1501, PartnerSale::query()->count());

        $svc = app(PartnerArchiveService::class);
        [$from, $to] = $svc->range('month', null);
        $mem = memory_get_peak_usage(true);
        $t = microtime(true);
        $built = $svc->buildZip($this->partner(), $from, $to, ['invoices'], 'test');
        $seconds = microtime(true) - $t;
        fwrite(STDERR, sprintf("\n[archive speed] 1501 invoices: %.1f s (%.0f invoices/s), zip %.1f MB, peak memory +%.0f MB\n",
            $seconds, 1501 / max($seconds, 0.001), $built['bytes'] / 1048576, (memory_get_peak_usage(true) - $mem) / 1048576));
        $this->assertGreaterThan(0, $built['bytes']);
        @unlink($built['path']);
    }
}
