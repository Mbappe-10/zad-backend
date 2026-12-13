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
        return response($this->invoices->orderHtml($this->find($token)))->header('X-Robots-Tag', 'noindex');
    }

    public function orderPdf(string $token): Response
    {
        $sale = $this->find($token);

        return response($this->invoices->orderPdf($sale), 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="order-'.$sale->order_id.'.pdf"', 'X-Robots-Tag' => 'noindex']);
    }

    public function merged(string $token): Response
    {
        return response(app(\App\Services\Partners\PartnerCashierSalesService::class)->mergedHtml($this->findMerged($token), false))->header('X-Robots-Tag', 'noindex');
    }

    public function mergedPdf(string $token): Response
    {
        $m = $this->findMerged($token);

        return response(app(\App\Services\Partners\PartnerCashierSalesService::class)->mergedPdf($m), 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$m->number.'.pdf"', 'X-Robots-Tag' => 'noindex']);
    }

    private function findMerged(string $token): object
    {
        $m = \Illuminate\Support\Facades\DB::table('partner_merged_receipts')->where('public_token', $token)->first();
        abort_if($m === null, 404);

        return $m;
    }

    private function find(string $token): PartnerSale
    {
        return PartnerSale::query()->where('public_token', $token)->firstOrFail();
    }
}
