<?php

namespace Tests\Feature\Api;

use App\Models\AppProfile;
use App\Models\CashierStaff;
use App\Models\FamilyCashierGrant;
use App\Models\ProductiveFamily;
use App\Models\SaleReceipt;
use App\Models\SaleReturn;
use App\Models\Store;
use App\Models\User;
use App\Services\App\CashierArchiveService;
use App\Services\App\CashierBillService;
use App\Services\App\CashierContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** «فواتير المشتريات والمصروفات» (photographed, owner approves) and «الملف الضريبي والمحاسبي». */
final class CashierBillsTaxFileTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/app/family/cashier';

    private Store $store;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('r2_contracts');
        Storage::fake('local');
        $family = ProductiveFamily::query()->create(['code' => 'PF-BILLS', 'owner_name' => 'سالم', 'phone' => '0551112222', 'status' => 'approved']);
        $this->store = Store::query()->create([
            'productive_family_id' => $family->id, 'name_ar' => 'كوفي ستارت', 'slug' => 'coffee-start', 'status' => 'cashier_only', 'is_open' => true,
        ]);
        $this->store->forceFill(['vat_number' => '311111111100003', 'tax_trade_name' => 'مؤسسة كوفي ستارت'])->save();
        $this->owner = User::factory()->create(['name' => 'سالم']);
        AppProfile::query()->create(['user_id' => $this->owner->id, 'productive_family_id' => $family->id,
            'roles' => ['productive_family'], 'active_mode' => 'productive_family']);
        FamilyCashierGrant::query()->create(['productive_family_id' => $family->id, 'source' => 'owner_grant',
            'starts_at' => now()->subMinute(), 'ends_at' => now()->addDays(30)]);
        Sanctum::actingAs($this->owner);
    }

    private static function qr(string $seller, string $vat, string $time, string $total, string $tax): string
    {
        $tlv = '';
        foreach ([1 => $seller, 2 => $vat, 3 => $time, 4 => $total, 5 => $tax] as $t => $v) {
            $tlv .= chr($t).chr(strlen($v)).$v;
        }

        return base64_encode($tlv);
    }

    private function bill(array $over = []): \Illuminate\Testing\TestResponse
    {
        return $this->post(self::API.'/bills', array_replace([
            'kind' => 'purchase', 'category' => 'raw', 'invoice_at' => now('Asia/Riyadh')->subDay()->format('Y-m-d H:i:s'),
            'total' => '115', 'vat_amount' => '15', 'method' => 'transfer', 'via' => 'camera',
            'qr' => self::qr('مؤسسة البن', '300000000000003', now()->subDay()->toIso8601String(), '115.00', '15.00'),
            'photo' => UploadedFile::fake()->image('invoice.jpg', 600, 900),
        ], $over), ['Accept' => 'application/json']);
    }

    public function test_the_invoice_qr_fills_the_bill_and_the_owner_bill_counts_with_its_photo(): void
    {
        $this->travelTo(now()->startOfMonth()->addDays(14)->setTime(9, 0)); // never at the edge of a month
        $this->freezeSecond(); // the same invoice twice means the same second on both
        $read = CashierBillService::readQr(self::qr('مؤسسة البن', '300000000000003', '2026-12-13T10:00:00Z', '115.00', '15.00'));
        $this->assertSame('300000000000003', $read['vat_number']);
        $this->assertEquals(15, $read['vat']);
        $this->assertNull(CashierBillService::readQr('not a qr'));

        $b = $this->bill()->assertCreated()->json('data');
        $this->assertSame('approved', $b['status']);
        $this->assertSame('مؤسسة البن', $b['supplier_name']);
        $this->assertSame('300000000000003', $b['supplier_vat']);
        $this->assertEquals(15, $b['input_vat']);
        $this->assertSame([], $b['flags']);
        $this->get(self::API.'/bills/'.$b['id'].'/photo')->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        // The same invoice again is flagged; an amount that differs from the QR too.
        $again = $this->bill()->assertCreated()->json('data');
        $this->assertContains('duplicate', array_column($again['flags'], 'key'));
        $odd = $this->bill(['total' => '200', 'qr' => self::qr('مورد', '300000000000003', now()->toIso8601String(), '150.00', '19.57')])->json('data');
        $this->assertContains('mismatch', array_column($odd['flags'], 'key'));
        // No valid supplier VAT number: recorded, but no input VAT.
        $plain = $this->bill(['qr' => null, 'supplier_name' => 'بقالة', 'supplier_vat' => '123'])->json('data');
        $this->assertEquals(0, $plain['input_vat']);
        $this->assertEqualsCanonicalizing(['no_qr', 'no_vat'], array_column($plain['flags'], 'key'));
        // A photo is required; a future invoice is refused.
        $this->bill(['photo' => null])->assertUnprocessable()->assertJsonValidationErrors('photo');
        $this->bill(['invoice_at' => now()->addDays(5)->format('Y-m-d H:i:s'), 'qr' => null])->assertUnprocessable();

        $month = $this->getJson(self::API.'/bills')->assertOk()->json('data');
        $this->assertSame(4, count($month['items']));
        $this->assertTrue($month['can_decide']);
    }

    public function test_an_employee_bill_waits_for_the_owner_and_gallery_is_locked_unless_allowed(): void
    {
        $staff = CashierStaff::query()->create(['store_id' => $this->store->id, 'name' => 'محاسب المحل', 'role' => 'purchaser', 'permissions' => ['bills'], 'active' => true]);
        $ctx = new CashierContext($this->store, $staff);
        $svc = app(CashierBillService::class);
        $data = ['kind' => 'expense', 'category' => 'maintenance', 'invoice_at' => now()->subHour()->toDateTimeString(), 'total' => 230, 'vat_amount' => 30,
            'supplier_vat' => '300000000000003', 'supplier_name' => 'شركة الصيانة', 'method' => 'cash'];
        $b = $svc->record($this->store, $ctx, $data + ['via' => 'camera'], UploadedFile::fake()->image('r.jpg'), 'محاسب المحل');
        $this->assertSame('pending', $b['status']);
        $this->assertEquals(0, $b['input_vat']);
        try {
            $svc->record($this->store, $ctx, $data + ['via' => 'gallery'], UploadedFile::fake()->image('g.jpg'), 'محاسب المحل');
            $this->fail('gallery should be locked');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('photo', $e->errors());
        }
        $this->putJson(self::API.'/bills/settings', ['allow_gallery' => true])->assertOk()->assertJsonPath('data.gallery_setting', true);
        $g = $svc->record($this->store->refresh(), $ctx, $data + ['via' => 'gallery', 'total' => 115, 'vat_amount' => 15], UploadedFile::fake()->image('g.jpg'), 'محاسب المحل');
        $this->assertContains('gallery', array_column($g['flags'], 'key'));

        $this->postJson(self::API.'/bills/'.$b['id'].'/decision', ['action' => 'approve'])->assertOk()
            ->assertJsonPath('data.status', 'approved')->assertJsonPath('data.input_vat', 30)->assertJsonPath('data.decided_by', 'سالم');
        $this->postJson(self::API.'/bills/'.$g['id'].'/decision', ['action' => 'reject', 'reason' => 'مو فاتورة المحل'])->assertOk()
            ->assertJsonPath('data.status', 'rejected');
    }

    public function test_the_tax_file_has_the_return_box_by_box_the_invoices_the_journal_and_the_purchases(): void
    {
        $this->travelTo(now()->startOfMonth()->addDays(14)->setTime(9, 0)); // never at the edge of a month
        $at = Carbon::now('Asia/Riyadh')->startOfMonth()->addDays(2)->setTime(10, 15);
        foreach ([[115, 15, 'cash'], [230, 30, 'network'], [57.5, 7.5, 'network']] as $i => [$total, $vat, $method]) {
            $r = SaleReceipt::query()->create([
                'public_token' => Str::random(40), 'sale_type' => 'quick', 'channel' => 'shop', 'store_id' => $this->store->id,
                'store_name' => 'كوفي ستارت', 'payment_method' => $method, 'subtotal' => $total, 'delivery_fee' => 0, 'discount' => 0,
                'total' => $total, 'status' => 'paid', 'issued_at' => $at->copy()->addMinutes($i)->utc(),
                'items' => [['name' => 'لاتيه', 'quantity' => 1, 'unit_price' => $total, 'total' => $total]],
                'seller_trade_name' => 'مؤسسة كوفي ستارت', 'seller_vat_number' => '311111111100003', 'vat_rate' => 15, 'vat_amount' => $vat,
                'number' => 'CS-'.($i + 1),
            ]);
        }
        SaleReturn::query()->create(['store_id' => $this->store->id, 'sale_receipt_id' => $r->id, 'number' => 'CN-1', 'public_token' => Str::random(40),
            'items' => [['name' => 'لاتيه', 'quantity' => 1, 'unit_price' => 57.5]], 'subtotal' => 57.5, 'discount' => 0, 'vat_amount' => 7.5,
            'total' => 57.5, 'reason' => 'خطأ', 'refund_method' => 'network', 'issued_at' => $at->copy()->addHour()->utc()]);
        $this->bill(['invoice_at' => $at->copy()->addHours(2)->format('Y-m-d H:i:s'), 'qr' => null, 'supplier_name' => 'مؤسسة البن',
            'supplier_vat' => '300000000000003'])->assertCreated();

        $svc = app(CashierArchiveService::class);
        [$from, $to] = $svc->range('month', $at->format('Y-m'));
        $built = $svc->buildZip($this->store, $from, $to, 'سالم');
        // Sales VAT 15+30+7.5 = 52.5, minus the credit note 7.5 = 45; purchases VAT 15; due 30.
        $this->assertEquals(45, $built['summary']['output_vat']);
        $this->assertEquals(15, $built['summary']['input_vat']);
        $this->assertEquals(30, $built['summary']['vat_due']);
        $this->assertTrue($built['summary']['balanced']);
        $zip = new \ZipArchive();
        $zip->open($built['path']);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        foreach (['00-الملخص/ملخص-الفترة.pdf', '01-إقرار-ضريبة-القيمة-المضافة/نموذج-الإقرار.xlsx', '01-إقرار-ضريبة-القيمة-المضافة/نموذج-الإقرار.pdf',
            '02-الفواتير/الفواتير.pdf', '03-الإشعارات-الدائنة/الإشعارات-الدائنة.pdf', '04-المبيعات/سجل-المبيعات.xlsx',
            '05-القيود-المحاسبية/دفتر-اليومية-وميزان-المراجعة.xlsx', '06-الفوترة-الإلكترونية/حالة-المستندات-لدى-الهيئة.xlsx',
            '08-المشتريات/فواتير-المشتريات.pdf', '08-المشتريات/المشتريات-والمصروفات.xlsx', 'الفهرس.json', 'اقرأني.txt'] as $want) {
            $this->assertContains($want, $names, $want);
        }
        // For review in the CI log: the files the accountant opens first.
        foreach (['00-الملخص/ملخص-الفترة.pdf' => 'summary', '01-إقرار-ضريبة-القيمة-المضافة/نموذج-الإقرار.pdf' => 'vat',
            '02-الفواتير/الفواتير.pdf' => 'invoices', '08-المشتريات/فواتير-المشتريات.pdf' => 'purchases',
            '05-القيود-المحاسبية/دفتر-اليومية-وميزان-المراجعة.xlsx' => 'journal', '01-إقرار-ضريبة-القيمة-المضافة/نموذج-الإقرار.xlsx' => 'vatx'] as $f => $tag) {
            @mkdir(base_path('ci-previews'), 0775, true);
            file_put_contents(base_path('ci-previews/taxfile-'.$tag.'.'.pathinfo($f, PATHINFO_EXTENSION)), (string) $zip->getFromName($f));
        }
        $index = json_decode((string) $zip->getFromName('الفهرس.json'), true);
        $this->assertSame(hash('sha256', (string) $zip->getFromName('02-الفواتير/الفواتير.pdf')), $index['files']['02-الفواتير/الفواتير.pdf']);
        $zip->close();
        @unlink($built['path']);

        // Through the API: the owner asks, the scheduler builds, the owner downloads.
        $job = $this->postJson(self::API.'/tax-file/jobs', ['scope' => 'month', 'month' => $at->format('Y-m')])->assertStatus(202)->json('data');
        $this->assertSame(1, $svc->work());
        $ready = $this->getJson(self::API.'/tax-file/jobs/'.$job['id'])->assertOk()->json('data');
        $this->assertSame('ready', $ready['status']);
        $this->assertSame(30, (int) $ready['summary']['vat_due']);
        $this->get(self::API.'/tax-file/jobs/'.$job['id'].'/file')->assertOk()->assertHeader('Content-Type', 'application/zip');
        $this->getJson(self::API.'/tax-file')->assertOk()->assertJsonPath('data.vat_registered', true);
    }
}
