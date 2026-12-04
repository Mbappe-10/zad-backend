<?php

namespace App\Services\Partners;

use App\Models\PartnerAccount;
use App\Models\PartnerAgencySignature;
use App\Models\PartnerFamily;
use App\Models\PartnerSettlement;
use App\Models\PartnerSettlementRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Mpdf\Mpdf;

/**
 * «إقرار استلام المستحقات» (A4, server-rendered): partner identity and stamp, family and its free-lance document,
 * agency contract, receipt and withdrawal numbers, the period and the sales it covers, the partner's commission,
 * returns, net due, the amount actually paid, method, masked bank details, reference or cash handover,
 * the family's signatures and their times. Built from the locked records, so it never changes afterwards.
 */
class PartnerPayoutReceiptService
{
    public function data(PartnerSettlementRequest $r): array
    {
        $s = PartnerSettlement::query()->findOrFail($r->partner_settlement_id);
        $family = PartnerFamily::query()->findOrFail($r->partner_family_id);
        $partner = PartnerAccount::query()->findOrFail($r->partner_account_id);
        $view = app(PartnerSettlementService::class)->familyView($s, $family->id, true);
        $contract = PartnerAgencySignature::query()->where('partner_family_id', $family->id)->latest('id')->first();
        $lines = collect(app(PartnerFinanceService::class)->statementLines($s, $family->id));
        $brand = app(PartnerFamilyService::class)->brand($partner);

        return [
            'number' => 'RCPT-'.$r->number,
            'request' => $r->number,
            'status' => $r->status,
            'partner' => ['name' => $brand['name'], 'legal' => $partner->legal_name, 'unified' => $partner->unified_number,
                'logo' => $brand['logo'] ?? null, 'stamp' => $contract?->stamp],
            'family' => ['store' => $family->store_name, 'owner' => $family->owner_name, 'fl' => $family->fl_number,
                'id_last4' => $family->national_id_last4],
            'contract' => $contract?->contract_number,
            'period' => ['from' => $lines->min('at') ? substr((string) $lines->min('at'), 0, 10) : null,
                'to' => $lines->max('at') ? substr((string) $lines->max('at'), 0, 10) : null],
            'lines' => $lines->count(),
            'sales' => round((float) $lines->where('kind', 'sale')->sum('total'), 2),
            'returns' => round(abs((float) $lines->where('kind', 'return')->sum('total')), 2),
            'commission' => (float) $view['commission'],
            'commission_vat' => null, // the partner's commission VAT, when it is VAT-registered, is invoiced to the family separately
            'adjustments' => (float) DB::table('partner_adjustments')->where('partner_account_id', $partner->id)->where('partner_family_id', $family->id)
                ->where('reference', $r->number)->sum('amount'),
            'net' => (float) $view['due'],
            'paid' => (float) ($view['payout']['amount'] ?? 0),
            'method' => $r->method === 'cash' ? 'نقداً' : 'تحويل بنكي',
            'bank' => $r->method === 'bank_transfer' ? ['holder' => $r->account_holder, 'bank' => $r->bank_name,
                'iban' => PartnerWithdrawalService::mask($r->iban_last4)] : null,
            'reference' => $view['payout']['reference'] ?? null,
            'handover' => $r->cash_handover,
            'paid_at' => $view['payout']['paid_at'] ?? null,
            'request_signature' => $r->signature, 'request_signed_at' => $r->signed_at,
            'receipt_signature' => $view['receipt']['signature'] ?? null, 'receipt_signed_at' => $view['receipt']['signed_at'] ?? null,
        ];
    }

    public function pdf(PartnerSettlementRequest $r): string
    {
        $d = $this->data($r);
        $temp = storage_path('app/private/agency-invoice-mpdf');
        File::ensureDirectoryExists($temp);
        $pdf = new Mpdf(['mode' => 'utf-8', 'format' => 'A4', 'tempDir' => $temp, 'autoScriptToLang' => true, 'autoLangToFont' => true,
            'margin_left' => 14, 'margin_right' => 14, 'margin_top' => 12, 'margin_bottom' => 12]);
        $pdf->SetDirectionality('rtl');
        $pdf->SetTitle('إقرار استلام مستحقات '.$d['number']);
        $img = [];
        foreach (['logo' => $d['partner']['logo'], 'stamp' => $d['partner']['stamp'], 'sig1' => $d['request_signature'], 'sig2' => $d['receipt_signature']] as $k => $v) {
            if (is_string($v) && preg_match('#^data:image/[a-z]+;base64,(.+)$#', $v, $m)) {
                $pdf->imageVars[$k] = base64_decode($m[1]);
                $img[$k] = 'var:'.$k;
            }
        }
        $pdf->WriteHTML(view('receipts.payout-receipt', ['d' => $d, 'img' => $img])->render());

        return $pdf->Output('', 'S');
    }
}
