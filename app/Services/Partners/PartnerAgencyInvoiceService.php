<?php

namespace App\Services\Partners;

use App\Models\PartnerAccount;
use App\Models\PartnerSale;
use App\Models\SaleReceipt;
use App\Models\Store;
use Illuminate\Support\Facades\File;
use Mpdf\Mpdf;

/**
 * The partner's 80 mm sale document (approved layout): centred header, sale details, a four-column item table
 * (item, qty, price, total), the money summary, thanks and refund policy from the partner's invoice settings,
 * and ONE large QR — the ZATCA QR when the seller is VAT-registered, otherwise the digital-invoice verification QR.
 * Used for agency sales (a family is the seller) and for the partner's own products (the partner is the seller).
 * Rendered on the server (mPDF), so Arabic, digits and symbols always print right.
 */
class PartnerAgencyInvoiceService
{
    public const METHODS = ['cash' => 'نقداً', 'card' => 'شبكة', 'mada' => 'شبكة', 'transfer' => 'تحويل', 'apple_pay' => 'Apple Pay',
        'online' => 'دفع إلكتروني', 'other' => 'أخرى'];

    public function publicUrl(PartnerSale $sale): string
    {
        return rtrim((string) config('app.url'), '/').'/a/'.$sale->public_token;
    }

    /** The partner's invoice settings (shared by every document of this partner). */
    public static function settings(PartnerAccount $p): array
    {
        $brand = app(PartnerFamilyService::class)->brand($p);

        return [
            'name' => $brand['name'], 'logo' => is_string($brand['logo'] ?? null) && str_starts_with($brand['logo'], 'data:image/') ? $brand['logo'] : null,
            'legal' => $p->legal_name, 'cr' => $p->cr_number ?: $p->unified_number, 'phone' => $p->invoice_phone, 'address' => $p->invoice_address,
            'thanks' => $p->invoice_thanks ?: 'شكراً لتسوقكم من متجر '.$brand['name'],
            'policy' => $p->invoice_refund_policy ?: 'المواد الغذائية لا تسترجع بعد فتحها، دون الإخلال بحقوق المستهلك النظامية.',
        ];
    }

    public function data(PartnerSale $sale): array
    {
        $sale->loadMissing('items');
        $seller = (array) $sale->seller;
        $partner = PartnerAccount::query()->findOrFail($sale->partner_account_id);
        $set = self::settings($partner);
        $vatOn = (float) $sale->vat > 0 && ! empty($seller['vat_number']);
        $url = $this->publicUrl($sale);
        $total = (float) $sale->total;

        return $this->shape($set, [
            'agency' => true,
            'title' => $vatOn ? 'فاتورة ضريبية مبسطة بالوكالة' : 'فاتورة بيع بالوكالة',
            'seller' => $seller['store_name'] ?? '', 'fl' => $seller['fl_number'] ?? null,
            'contract' => $sale->contract_number, 'vat_number' => $vatOn ? $seller['vat_number'] : null,
            'number' => $sale->invoice_number, 'issued' => $sale->created_at,
            'cashier' => $sale->cashier_name, 'branch' => null,
            'method' => $sale->payment_method,
            'items' => $sale->items->map(fn ($i) => ['name' => $i->name, 'qty' => (int) $i->qty, 'price' => (float) $i->unit_price, 'total' => (float) $i->line_total])->all(),
            'before_tax' => $vatOn ? (float) $sale->subtotal : $total, 'discount' => 0.0, 'vat' => $vatOn ? (float) $sale->vat : null, 'total' => $total,
            'qr' => $vatOn && $sale->qr ? $sale->qr : $url, 'qr_tax' => $vatOn && $sale->qr,
            'url' => $url, 'pdf_url' => $url.'/pdf',
            'buyer' => $sale->customer_name ?? null, 'buyer_vat' => $sale->customer_vat_number ?? null,
        ]);
    }

    /** Case C: the partner's own products at its cashier. The partner is the seller; no agency is shown. */
    /** The partner that owns this receipt's store, if any (case C only applies to partner stores). */
    public static function partnerFor(SaleReceipt $r): ?PartnerAccount
    {
        $fam = Store::query()->whereKey($r->store_id)->value('productive_family_id');

        return $fam ? PartnerAccount::query()->where('productive_family_id', $fam)->first() : null;
    }

    /** Case C: the partner's own products at its cashier. The partner is the seller; no agency lines. */
    public function fromReceipt(SaleReceipt $r, PartnerAccount $partner): array
    {
        $set = self::settings($partner);
        $p = app(\App\Services\SaleReceiptService::class)->payload($r);
        $tax = $p['tax'];

        return $this->shape($set, [
            'agency' => false,
            'title' => $tax ? 'فاتورة ضريبية مبسطة' : 'فاتورة بيع',
            'seller' => $set['legal'] ?: $set['name'], 'fl' => null, 'contract' => null, 'vat_number' => $tax['seller_vat_number'] ?? null,
            'number' => $r->number, 'issued' => $r->issued_at, 'cashier' => $p['staff_name'], 'branch' => null,
            'method' => $r->payment_method,
            'items' => collect($p['items'])->map(fn ($i) => ['name' => $i['name'] ?? '', 'qty' => (int) ($i['quantity'] ?? $i['qty'] ?? 1),
                'price' => (float) ($i['unit_price'] ?? $i['price'] ?? 0),
                'total' => round((float) ($i['quantity'] ?? $i['qty'] ?? 1) * (float) ($i['unit_price'] ?? $i['price'] ?? 0), 2)])->all(),
            'before_tax' => $tax ? (float) $tax['net'] : (float) $r->total, 'discount' => (float) $r->discount,
            'vat' => $tax ? (float) $tax['vat'] : null, 'total' => (float) $r->total,
            'qr' => $tax['qr'] ?? $p['url'], 'qr_tax' => ! empty($tax['qr']), 'url' => $p['url'], 'pdf_url' => $p['url'].'/pdf',
        ]);
    }

    private function shape(array $set, array $d): array
    {
        $method = $d['method'];
        $total = $d['total'];

        return $d + [
            'partner' => $set,
            'issued_local' => $d['issued']?->copy()->timezone('Asia/Riyadh'),
            'method_label' => self::METHODS[$method] ?? ($method ?: '—'),
            // Tendered cash and change are not recorded by the cashier, so they are not printed (never invented).
            'paid' => $d['paid'] ?? null, 'net' => $d['net'] ?? null, 'change' => $d['change'] ?? null,
            'cash' => $method === 'cash' ? $total : null,
            'card' => in_array($method, ['card', 'mada'], true) ? $total : null,
            'count' => array_sum(array_column($d['items'], 'qty')),
        ];
    }

    public function pdf(PartnerSale|array $sale): string
    {
        $d = is_array($sale) ? $sale : $this->data($sale);
        $temp = storage_path('app/private/agency-invoice-mpdf');
        File::ensureDirectoryExists($temp);
        $long = array_sum(array_map(fn ($i) => (int) ceil(mb_strlen($i['name']) / 22), $d['items']));
        $height = 200 + 7 * $long + ($d['vat'] !== null ? 12 : 0) + ($d['partner']['logo'] ? 24 : 0) + ($d['agency'] ? 20 : 0);
        $pdf = new Mpdf(['mode' => 'utf-8', 'format' => [80, $height], 'tempDir' => $temp, 'autoScriptToLang' => true, 'autoLangToFont' => true,
            'margin_left' => 4, 'margin_right' => 4, 'margin_top' => 4, 'margin_bottom' => 4]);
        $pdf->SetDirectionality('rtl');
        $pdf->SetTitle($d['title'].' '.$d['number']);
        $logo = null;
        if ($d['partner']['logo'] && preg_match('#^data:image/[a-z]+;base64,(.+)$#', $d['partner']['logo'], $m)) {
            $pdf->imageVars['logo'] = base64_decode($m[1]);
            $logo = 'var:logo';
        }
        $pdf->WriteHTML(view('receipts.agency', ['d' => $d, 'pdf' => true, 'logo' => $logo, 'qrSvg' => null])->render());

        return $pdf->Output('', 'S');
    }

    /** Case D: the summary of one basket from several families, with one QR that opens every document. */
    private function orderData(PartnerSale $sale): array
    {
        abort_unless($sale->order_id !== null, 404);
        $url = $this->publicUrl($sale).'/order';

        return ['sales' => PartnerSale::query()->where('order_id', $sale->order_id)->orderBy('id')->get(), 'invoices' => $this, 'url' => $url,
            'p' => self::settings(PartnerAccount::query()->findOrFail($sale->partner_account_id)),
            'orderNumber' => \App\Models\Order::query()->whereKey($sale->order_id)->value('number')];
    }

    public function orderHtml(PartnerSale $sale): string
    {
        $d = $this->orderData($sale);

        return view('receipts.agency-order', $d + ['pdf' => false, 'qr' => app(\App\Services\App\StoreTaxService::class)->qrSvg($d['url'], 190)])->render();
    }

    public function orderPdf(PartnerSale $sale): string
    {
        $d = $this->orderData($sale);
        $temp = storage_path('app/private/agency-invoice-mpdf');
        File::ensureDirectoryExists($temp);
        $pdf = new Mpdf(['mode' => 'utf-8', 'format' => [80, 120 + 14 * $d['sales']->count()], 'tempDir' => $temp, 'autoScriptToLang' => true, 'autoLangToFont' => true,
            'margin_left' => 4, 'margin_right' => 4, 'margin_top' => 4, 'margin_bottom' => 4]);
        $pdf->SetDirectionality('rtl');
        $pdf->WriteHTML(view('receipts.agency-order', $d + ['pdf' => true, 'qr' => null])->render());

        return $pdf->Output('', 'S');
    }

    public function html(PartnerSale|array $sale): string
    {
        $d = is_array($sale) ? $sale : $this->data($sale);

        return view('receipts.agency', ['d' => $d, 'pdf' => false, 'logo' => $d['partner']['logo'],
            'qrSvg' => app(\App\Services\App\StoreTaxService::class)->qrSvg($d['qr'], 190)])->render();
    }
}
