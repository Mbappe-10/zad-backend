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

    private function find(string $token): PartnerSale
    {
        return PartnerSale::query()->where('public_token', $token)->firstOrFail();
    }
}
