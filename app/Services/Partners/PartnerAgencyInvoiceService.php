<?php

namespace App\Services\Partners;

use App\Models\PartnerAccount;
use App\Models\PartnerSale;
use App\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Mpdf\Mpdf;

/**
 * The agency invoice in the long 80 mm till style (like a regular simplified tax invoice):
 * the partner's logo and name on top, the seller (family) and its agent clearly, a big invoice number,
 * a qty / item / unit price / amount table, VAT lines when the seller is VAT-registered, and the ZATCA QR.
 * Rendered on the server (mPDF), so Arabic, digits and symbols always print right.
 */
class PartnerAgencyInvoiceService
{
    public const METHODS = ['cash' => 'نقداً', 'card' => 'شبكة', 'transfer' => 'تحويل', 'apple_pay' => 'Apple Pay', 'online' => 'دفع إلكتروني', 'other' => 'أخرى'];

    public function publicUrl(PartnerSale $sale): string
    {
        return rtrim((string) config('app.url'), '/').'/a/'.$sale->public_token;
    }

    public function data(PartnerSale $sale): array
    {
        $sale->loadMissing('items');
        $seller = (array) $sale->seller;
        $agent = (array) $sale->agent;
        $partner = PartnerAccount::query()->find($sale->partner_account_id);
        $store = $partner ? Store::query()->where('productive_family_id', $partner->productive_family_id)->orderBy('id')->first() : null;
        $address = null;
        if ($store) {
            $style = app(\App\Services\App\ReceiptStyleService::class)->settings($store);
            $address = $style['address'] ?? null;
            if (! $address && $store->city_id) {
                $c = DB::table('cities')->where('id', $store->city_id)->first();
                $address = $c->name_ar ?? ($c->name ?? null);
            }
        }
        $vatOn = (float) $sale->vat > 0 && ! empty($seller['vat_number']);
        $items = $sale->items->map(fn ($i) => [
            'name' => $i->name, 'qty' => (int) $i->qty,
            'unit' => $vatOn ? round((float) $i->unit_price / 1.15, 2) : (float) $i->unit_price,
            'total' => (float) $i->line_total,
        ])->values()->all();

        return [
            'number' => $sale->invoice_number,
            'order' => PartnerSale::query()->where('partner_account_id', $sale->partner_account_id)->where('id', '<=', $sale->id)->count(),
            'issued' => $sale->created_at?->copy()->timezone('Asia/Riyadh'),
            'title' => $vatOn ? 'فاتورة ضريبية مبسطة' : 'فاتورة بيع بالوكالة',
            'vat_on' => $vatOn,
            // Public copy: the seller's trade name and documents only, never the owner's personal data.
            'seller' => ['store' => $seller['store_name'] ?? '',
                'fl' => $seller['fl_number'] ?? null, 'vat' => $seller['vat_number'] ?? null],
            'agent' => ['name' => $agent['name'] ?? '', 'legal' => $agent['legal_name'] ?? null, 'unified' => $agent['unified_number'] ?? null,
                'logo' => is_string($agent['logo'] ?? null) && str_starts_with($agent['logo'], 'data:image/') ? $agent['logo'] : null],
            'contract' => $sale->contract_number,
            'cashier' => $sale->cashier_name,
            'channel' => $sale->channel === 'online' ? 'طلب إلكتروني' : 'بيع حضوري',
            'method' => self::METHODS[$sale->payment_method] ?? $sale->payment_method,
            'items' => $items,
            'count' => array_sum(array_column($items, 'qty')),
            'subtotal' => (float) $sale->subtotal, 'vat' => (float) $sale->vat, 'total' => (float) $sale->total,
            'zatca_qr' => $vatOn ? $sale->qr : null,
            'url' => $this->publicUrl($sale),
            'pdf_url' => $this->publicUrl($sale).'/pdf',
            'address' => $address,
        ];
    }

    public function pdf(PartnerSale $sale): string
    {
        $d = $this->data($sale);
        $temp = storage_path('app/private/agency-invoice-mpdf');
        File::ensureDirectoryExists($temp);
        $height = 165 + 9 * count($d['items']) + ($d['vat_on'] ? 62 : 0) + ($d['agent']['logo'] ? 22 : 0);
        $pdf = new Mpdf(['mode' => 'utf-8', 'format' => [80, $height], 'tempDir' => $temp, 'autoScriptToLang' => true, 'autoLangToFont' => true,
            'margin_left' => 4, 'margin_right' => 4, 'margin_top' => 4, 'margin_bottom' => 4]);
        $pdf->SetDirectionality('rtl');
        $pdf->SetTitle($d['title'].' '.$d['number']);
        $logo = null;
        if ($d['agent']['logo'] && preg_match('#^data:image/[a-z]+;base64,(.+)$#', $d['agent']['logo'], $m)) {
            $pdf->imageVars['logo'] = base64_decode($m[1]);
            $logo = 'var:logo';
        }
        $pdf->WriteHTML(view('receipts.agency', ['d' => $d, 'pdf' => true, 'logo' => $logo, 'qrSvg' => null, 'zatcaSvg' => null])->render());

        return $pdf->Output('', 'S');
    }

    public function html(PartnerSale $sale): string
    {
        $d = $this->data($sale);
        $tax = app(\App\Services\App\StoreTaxService::class);

        return view('receipts.agency', ['d' => $d, 'pdf' => false, 'logo' => $d['agent']['logo'],
            'qrSvg' => $tax->qrSvg($d['url'], 150), 'zatcaSvg' => $d['zatca_qr'] ? $tax->qrSvg($d['zatca_qr'], 150) : null])->render();
    }
}
