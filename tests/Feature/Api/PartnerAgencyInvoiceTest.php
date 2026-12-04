<?php

namespace Tests\Feature\Api;

use App\Models\CashierDevice;
use App\Models\PartnerSale;
use App\Services\App\CashierScreenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\PartnerOnlineFixture;
use Tests\TestCase;

/** The long 80 mm agency invoice: public page + PDF from the server, VAT lines and ZATCA QR when the seller is registered, QR on the menu screen. */
class PartnerAgencyInvoiceTest extends TestCase
{
    use PartnerOnlineFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPartnerFixture();
    }

    private function sale(int $pid): array
    {
        return $this->par()->postJson('/api/v1/app/partner/sales', [
            'family_id' => $this->familyId, 'items' => [['product_id' => $pid, 'qty' => 1]], 'payment_method' => 'cash',
        ])->assertCreated()->json('data');
    }

    public function test_invoice_has_a_public_page_and_an_80mm_pdf(): void
    {
        $cake = $this->product('كيكة', 40, 5);
        $sale = $this->sale($cake);
        $this->assertStringContainsString('/a/', $sale['public_url']);
        $token = basename($sale['public_url']);
        $html = $this->get('/a/'.$token)->assertOk()->getContent();
        $this->assertStringContainsString($sale['invoice_number'], $html);
        $this->assertStringContainsString('مطبخ أم محمد', $html);
        $this->assertStringContainsString('الوكيل بالعمولة', $html);
        $this->assertStringContainsString('فاتورة بيع بالوكالة', $html);
        $this->assertStringContainsString('Powered by ZAD Sync', $html);
        $this->assertStringContainsString('كود التحقق', $html);
        $this->assertStringNotContainsString('صاحبة المنشأة', $html);                 // no personal data on the public copy
        $this->assertStringContainsString('البائع غير مسجّل في ضريبة القيمة المضافة', $html);
        $pdf = $this->get('/a/'.$token.'/pdf')->assertOk();
        $this->assertSame('%PDF', substr($pdf->getContent(), 0, 4));
        @mkdir(storage_path('app/previews'), 0777, true);
        file_put_contents(storage_path('app/previews/agency-invoice-unregistered.pdf'), $pdf->getContent());
        $this->get('/a/'.str_repeat('x', 40))->assertNotFound();
    }

    public function test_vat_registered_seller_gets_a_simplified_tax_invoice_with_15_percent(): void
    {
        DB::table('partner_families')->where('id', $this->familyId)->update(['vat_number' => '310000000000003']);
        $cake = $this->product('كيكة', 115, 5);
        $sale = $this->sale($cake);
        $this->assertEqualsWithDelta(15, $sale['vat'], 0.001);
        $html = $this->get('/a/'.basename($sale['public_url']))->assertOk()->getContent();
        $this->assertStringContainsString('فاتورة ضريبية مبسطة', $html);
        $this->assertStringContainsString('ضريبة القيمة المضافة (15%)', $html);
        $this->assertStringContainsString('310000000000003', $html);
        $this->assertSame(2, substr_count($html, '<svg'));
        @mkdir(storage_path('app/previews'), 0777, true);
        file_put_contents(storage_path('app/previews/agency-invoice-vat.pdf'), $this->get('/a/'.basename($sale['public_url']).'/pdf')->assertOk()->getContent());                             // ZATCA QR + verification QR
    }

    public function test_menu_screen_shows_the_agency_invoice_qr_right_after_the_sale(): void
    {
        $device = CashierDevice::query()->create(['store_id' => $this->store()->id, 'kind' => 'menu', 'name' => 'شاشة المنيو', 'token_hash' => hash('sha256', 'menu')]);
        $cake = $this->product('كيكة', 40, 5);
        $sale = $this->sale($cake);
        $r = app(CashierScreenService::class)->receipt($device);
        $this->assertSame('a'.$sale['id'], $r['id']);
        $this->assertSame($sale['public_url'], $r['url']);
        $this->assertEqualsWithDelta(40, $r['total'], 0.001);
        $this->assertNotEmpty(PartnerSale::query()->value('public_token'));
    }
}
