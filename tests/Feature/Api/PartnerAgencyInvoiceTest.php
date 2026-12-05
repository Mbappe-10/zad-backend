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
        $this->assertStringContainsString('البائع بالوكالة', $html);
        $this->assertStringContainsString('فاتورة بيع بالوكالة', $html);
        $this->assertStringContainsString('بيان الصنف', $html);
        $this->assertStringContainsString('شكراً لتسوقكم من متجر', $html);
        $this->assertSame(1, substr_count($html, '<svg'));                         // exactly one QR
        $this->assertStringContainsString('Powered by ZAD Sync', $html);
        $this->assertStringContainsString('كود التحقق', $html);
        $this->assertStringNotContainsString('صاحبة المنشأة', $html);                 // no personal data on the public copy
        $this->assertStringNotContainsString('ضريبة القيمة المضافة', $html);      // no VAT line for an unregistered family
        $pdf = $this->get('/a/'.$token.'/pdf')->assertOk();
        $this->assertSame('%PDF', substr($pdf->getContent(), 0, 4));
        @mkdir(base_path('ci-previews'), 0777, true);
        file_put_contents(base_path('ci-previews/A-unregistered.pdf'), $pdf->getContent());
        $this->get('/a/'.str_repeat('x', 40))->assertNotFound();
    }

    public function test_vat_registered_seller_gets_a_simplified_tax_invoice_with_15_percent(): void
    {
        DB::table('partner_families')->where('id', $this->familyId)->update(['vat_number' => '310000000000003', 'tax_status' => 'registered']);
        $cake = $this->product('كيكة', 115, 5);
        $sale = $this->sale($cake);
        $this->assertEqualsWithDelta(15, $sale['vat'], 0.001);
        $html = $this->get('/a/'.basename($sale['public_url']))->assertOk()->getContent();
        $this->assertStringContainsString('فاتورة ضريبية مبسطة بالوكالة', $html);
        $this->assertStringContainsString('ضريبة القيمة المضافة (15%)', $html);
        $this->assertStringContainsString('310000000000003', $html);
        $this->assertSame(1, substr_count($html, '<svg'));                         // ZATCA QR only
        $this->assertStringNotContainsString('كود التحقق', $html);
        @mkdir(base_path('ci-previews'), 0777, true);
        file_put_contents(base_path('ci-previews/B-registered.pdf'), $this->get('/a/'.basename($sale['public_url']).'/pdf')->assertOk()->getContent());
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

    public function test_invoice_settings_are_owner_only_and_appear_on_the_invoice(): void
    {
        $this->par()->putJson('/api/v1/app/partner/finance/invoice-settings', ['cr_number' => '7012345678', 'thanks' => 'شكراً لتسوقكم من متجر الاختبار',
            'refund_policy' => 'الاسترجاع خلال ٣ أيام مع الفاتورة.', 'phone' => '0550000000', 'address' => 'مكة المكرمة'])->assertOk();
        $this->par()->getJson('/api/v1/app/partner/finance/invoice-settings')->assertOk()->assertJsonPath('data.cr_number', '7012345678')
            ->assertJsonPath('data.families.0.tax_status', 'unregistered')
            ->assertJsonPath('data.families.0.contract_number', fn ($v) => is_string($v) && $v !== '');
        $sale = $this->sale($this->product('معمول بالتمر الفاخر محشي فستق حلبي وزن نصف كيلو', 40, 5));
        $html = $this->get('/a/'.basename($sale['public_url']))->assertOk()->getContent();
        $this->assertStringContainsString('7012345678', $html);
        $this->assertStringContainsString('الاسترجاع خلال ٣ أيام مع الفاتورة.', $html);
        $this->assertDatabaseHas('partner_finance_audits', ['action' => 'invoice.settings_changed']);
        // Another partner can never touch this partner's family.
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => '']);
        $this->registerPartnerViaGoogle('p2@example.com', ['legal_name' => 'مؤسسة ثانية', 'store_name' => 'ثاني', 'owner_name' => 'سارة',
            'phone' => '0551230002', 'pin' => '1111', 'pin_confirmation' => '1111'])->assertCreated();
        $this->putJson("/api/v1/app/partner/finance/families/{$this->familyId}/tax-status", ['tax_status' => 'review'])->assertNotFound();
        $this->assertSame('unregistered', DB::table('partner_families')->where('id', $this->familyId)->value('tax_status'));
    }

    public function test_multi_family_basket_summary_has_one_qr_and_matching_totals(): void
    {
        [, $t2] = $this->secondFamily();
        $cake = $this->product('كيكة', 100, 3);
        $sweet = $this->productFor($t2, 'بسبوسة بالقشطة', 50, 4);
        $this->publish([$cake, $sweet])->assertOk();
        $order = $this->order([[$this->window($cake), 1], [$this->window($sweet), 2]]);
        $order->update(['payment_status' => \App\Models\Order::PAYMENT_PAID]);
        $sales = PartnerSale::query()->where('order_id', $order->id)->get();
        $this->assertCount(2, $sales);
        $html = $this->get('/a/'.$sales[0]->public_token.'/order')->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, '<svg'));
        $this->assertStringContainsString('200.00 SAR', $html);                    // 100 + 2 × 50 = the order total
        foreach ($sales as $s) {
            $this->assertStringContainsString($s->invoice_number, $html);
        }
        $this->assertEqualsWithDelta((float) $order->total, $sales->sum('total'), 0.001);
        $pdf = $this->get('/a/'.$sales[0]->public_token.'/order/pdf')->assertOk()->getContent();
        $this->assertSame('%PDF', substr($pdf, 0, 4));
        @mkdir(base_path('ci-previews'), 0777, true);
        file_put_contents(base_path('ci-previews/D-basket-summary.pdf'), $pdf);
        file_put_contents(base_path('ci-previews/D-basket-invoice-1.pdf'), $this->get('/a/'.$sales[0]->public_token.'/pdf')->getContent());
    }

    public function test_partner_own_products_use_the_same_layout_without_agency_lines(): void
    {
        $this->par()->putJson('/api/v1/app/partner/finance/invoice-settings', ['cr_number' => '7012345678'])->assertOk();
        $store = $this->store();
        $r = \App\Models\SaleReceipt::query()->create(['number' => 'R-C-0001', 'store_id' => $store->id, 'store_name' => $store->name_ar ?? 'المتجر',
            'sale_type' => \App\Models\SaleReceipt::TYPE_CASHIER ?? 'cashier', 'channel' => 'cashier', 'payment_method' => 'cash', 'staff_name' => 'خالد',
            'items' => [['name' => 'قهوة عربية فاخرة محمصة تحميص متوسط ٢٥٠ جرام', 'quantity' => 2, 'unit_price' => 35], ['name' => 'تمر سكري', 'quantity' => 1, 'unit_price' => 30]],
            'subtotal' => 100, 'delivery_fee' => 0, 'discount' => 0, 'total' => 100, 'status' => 'paid', 'issued_at' => now(),
            'public_token' => str_repeat('c', 40)]);
        $html = $this->get('/r/'.$r->public_token)->assertOk()->getContent();
        $this->assertStringContainsString('فاتورة بيع', $html);
        $this->assertStringNotContainsString('بالوكالة', $html);
        $this->assertStringContainsString('7012345678', $html);
        $this->assertSame(1, substr_count($html, '<svg'));
        @mkdir(base_path('ci-previews'), 0777, true);
        file_put_contents(base_path('ci-previews/C-partner-own.pdf'), $this->get('/r/'.$r->public_token.'/pdf')->assertOk()->getContent());
    }
}
