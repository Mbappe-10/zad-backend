<?php

namespace App\Http\Controllers\Api\Receipts;

use App\Http\Controllers\Controller;
use App\Models\PartnerSale;
use App\Services\Partners\PartnerAgencyInvoiceService;
use Illuminate\Http\Response;

/** The agency invoice a customer opens from the QR on the menu screen, the paper invoice or WhatsApp. */
class PublicAgencyInvoiceController extends Controller
{
    public function __construct(private readonly PartnerAgencyInvoiceService $invoices) {}

    public function show(string $token): Response
    {
        return response($this->invoices->html($this->find($token)))->header('X-Robots-Tag', 'noindex');
    }

    public function pdf(string $token): Response
    {
        $sale = $this->find($token);

        return response($this->invoices->pdf($sale), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$sale->invoice_number.'.pdf"',
            'X-Robots-Tag' => 'noindex',
        ]);
    }

    /** One QR for a basket from several families: the summary, then each seller's own invoice. */
    public function order(string $token): Response
    {
        $sale = $this->find($token);
        abort_unless($sale->order_id !== null, 404);
        $sales = PartnerSale::query()->where('order_id', $sale->order_id)->orderBy('id')->get();
        $qr = app(\App\Services\App\StoreTaxService::class)->qrSvg($this->invoices->publicUrl($sale).'/order', 150);

        return response(view('receipts.agency-order', ['sales' => $sales, 'invoices' => $this->invoices, 'qr' => $qr,
            'agent' => (array) $sale->agent])->render())->header('X-Robots-Tag', 'noindex');
    }

    private function find(string $token): PartnerSale
    {
        return PartnerSale::query()->where('public_token', $token)->firstOrFail();
    }
}
