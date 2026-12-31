<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\PartnerAccount;
use App\Models\PartnerFamily;
use App\Models\PartnerSettlementRequest;
use App\Services\Partners\PartnerAccess;
use App\Services\Partners\PartnerPayoutReceiptService;
use App\Services\Partners\PartnerWithdrawalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** «طلب سحب المستحقات»: the family's side (portal session) and its partner's side (review, pay, settings). */
class PartnerWithdrawalController extends Controller
{
    public function __construct(
        private readonly PartnerWithdrawalService $withdrawals,
        private readonly PartnerPayoutReceiptService $receipts,
    ) {}

    // ---------------------------------------------------------------- family

    public function familyIndex(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->withdrawals->familyOverview($this->family($request))]);
    }

    public function familyStore(Request $request): JsonResponse
    {
        $d = $request->validate([
            'method' => ['required', 'in:cash,bank_transfer'], 'signature' => ['required', 'string', 'max:400000'],
            'amount' => ['required_without:full', 'nullable', 'numeric', 'min:0.01', 'max:10000000'], 'full' => ['sometimes', 'boolean'],
            'iban_certificate' => ['nullable', 'string', 'max:7100000'],
            'account_holder' => ['nullable', 'string', 'max:120'], 'bank_name' => ['nullable', 'string', 'max:80'],
            'iban' => ['nullable', 'string', 'max:40'], 'iban_confirmation' => ['nullable', 'string', 'max:40'],
            'note' => ['nullable', 'string', 'max:300'],
        ], ['method.required' => 'طريقة الاستلام مطلوبة.', 'signature.required' => 'التوقيع على الطلب مطلوب.']);
        $r = $this->withdrawals->request($this->family($request), $d, $request->ip());

        return response()->json(['data' => $this->withdrawals->payload($r, false), 'message' => 'وصل طلب السحب '.$r->number.'.'], 201);
    }

    public function familyAcknowledge(Request $request, int $withdrawal): JsonResponse
    {
        $d = $request->validate(['signature' => ['required', 'string', 'max:400000']]);
        $r = $this->withdrawals->acknowledge($this->family($request), $withdrawal, $d['signature'], $request->ip());

        return response()->json(['data' => $this->withdrawals->payload($r, false), 'message' => 'انحفظ إقرار الاستلام. شكراً لك.']);
    }

    public function familyReceipt(Request $request, int $withdrawal): Response
    {
        $r = PartnerSettlementRequest::query()->where('partner_family_id', $this->family($request)->id)->whereNotNull('number')->findOrFail($withdrawal);

        return $this->pdf($r);
    }

    // ---------------------------------------------------------------- partner

    public function index(Request $request): JsonResponse
    {
        $partner = $this->partner($request, ['owner', 'accountant', 'auditor']);

        return response()->json(['data' => ['minimum' => PartnerWithdrawalService::minimum($partner), 'settings' => $this->settingsPayload($partner),
            'requests' => $this->withdrawals->partnerList($partner, $request->query('status'))]]);
    }

    public function approve(Request $request, int $withdrawal): JsonResponse
    {
        $partner = $this->partner($request, ['owner']);
        $r = $this->withdrawals->approve($partner, $withdrawal, $this->actor($request), $request->input('pin'), $request->ip(),
            $request->has('certificate_match') ? $request->boolean('certificate_match') : null);

        return response()->json(['data' => $this->withdrawals->payload($r, true), 'message' => 'انعتمد الطلب. الحين اصرف المبلغ.']);
    }

    public function reject(Request $request, int $withdrawal): JsonResponse
    {
        $partner = $this->partner($request, ['owner']);
        $d = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300']], ['reason.required' => 'اكتب سبب الرفض.']);
        $r = $this->withdrawals->reject($partner, $withdrawal, $d['reason'], $this->actor($request), $request->ip(),
            $request->has('certificate_match') ? $request->boolean('certificate_match') : null);

        return response()->json(['data' => $this->withdrawals->payload($r, true), 'message' => 'انرفض الطلب ورجع المبلغ لرصيد الأسرة.']);
    }

    public function pay(Request $request, int $withdrawal): JsonResponse
    {
        $partner = $this->partner($request, ['owner']);
        $d = $request->validate(['reference' => ['nullable', 'string', 'max:120'], 'proof' => ['nullable', 'string', 'max:4600000'],
            'received_by' => ['nullable', 'string', 'max:120'], 'place' => ['nullable', 'string', 'max:120'], 'note' => ['nullable', 'string', 'max:300']]);
        $r = $this->withdrawals->pay($partner, $withdrawal, $d, $this->actor($request), $request->ip());

        return response()->json(['data' => $this->withdrawals->payload($r, true), 'message' => 'انسجل الصرف. بانتظار إقرار الأسرة بالاستلام.']);
    }

    public function receipt(Request $request, int $withdrawal): Response
    {
        return $this->pdf($this->withdrawals->find($this->partner($request, ['owner', 'accountant', 'auditor']), $withdrawal));
    }

    public function show(Request $request, int $withdrawal): JsonResponse
    {
        return response()->json(['data' => $this->withdrawals->detail($this->partner($request, ['owner', 'accountant', 'auditor']), $withdrawal)]);
    }

    /** The temporary IBAN certificate, only for the owner or accountant while the request is under review. Never a public link. */
    public function certificate(Request $request, int $withdrawal): Response
    {
        $f = $this->withdrawals->certificateFile($this->partner($request, ['owner', 'accountant']), $withdrawal);

        return response($f['bytes'], 200, ['Content-Type' => $f['mime'], 'Content-Disposition' => 'inline; filename="iban-certificate"',
            'Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex']);
    }

    public function settingsShow(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->settingsPayload($this->partner($request, ['owner', 'accountant', 'auditor']))]);
    }

    /** The partner's own payout settings; they touch no other partner and no direct family. */
    public function settings(Request $request): JsonResponse
    {
        $partner = $this->partner($request, ['owner']);
        $d = $request->validate(['min_withdrawal' => ['sometimes', 'numeric', 'min:1', 'max:100000'], 'wait_days' => ['sometimes', 'integer', 'min:0', 'max:60'],
            'cash_enabled' => ['sometimes', 'boolean'], 'bank_enabled' => ['sometimes', 'boolean'], 'notifications' => ['sometimes', 'boolean']]);
        $before = $this->settingsPayload($partner);
        $partner->forceFill(array_filter([
            'min_withdrawal' => isset($d['min_withdrawal']) ? round((float) $d['min_withdrawal'], 2) : null,
            'withdrawal_wait_days' => $d['wait_days'] ?? null,
            'withdrawal_cash_enabled' => $d['cash_enabled'] ?? null,
            'withdrawal_bank_enabled' => $d['bank_enabled'] ?? null,
            'withdrawal_notifications' => $d['notifications'] ?? null,
        ], fn ($v) => $v !== null));
        abort_if(! $partner->withdrawal_cash_enabled && ! $partner->withdrawal_bank_enabled, 422, 'خلّ طريقة صرف وحدة على الأقل مفعّلة.');
        $partner->save();
        app(\App\Services\Partners\PartnerFinanceAuditor::class)->log($partner->id, 'withdrawal.settings_changed', $this->actor($request),
            'partner', $partner->id, $before, $this->settingsPayload($partner), null, $request->ip());

        return response()->json(['data' => $this->settingsPayload($partner), 'message' => 'انحفظت إعدادات صرف المستحقات.']);
    }

    /** Invoice settings shown on every partner document; owner/managers read, owner writes. */
    public function invoiceSettingsShow(Request $request): JsonResponse
    {
        $partner = $this->partner($request, ['owner', 'manager', 'accountant']);

        return response()->json(['data' => $this->invoicePayload($partner)]);
    }

    public function invoiceSettings(Request $request): JsonResponse
    {
        $partner = $this->partner($request, ['owner']);
        $d = $request->validate(['cr_number' => ['nullable', 'string', 'max:20'], 'phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:200'], 'thanks' => ['nullable', 'string', 'max:120'], 'refund_policy' => ['nullable', 'string', 'max:400']]);
        $before = $this->invoicePayload($partner);
        $map = ['cr_number' => 'cr_number', 'phone' => 'invoice_phone', 'address' => 'invoice_address', 'thanks' => 'invoice_thanks', 'refund_policy' => 'invoice_refund_policy'];
        foreach ($map as $in => $col) {
            if (array_key_exists($in, $d)) {
                $partner->{$col} = $d[$in] !== null ? trim($d[$in]) : null;
            }
        }
        $partner->save();
        app(\App\Services\Partners\PartnerFinanceAuditor::class)->log($partner->id, 'invoice.settings_changed', $this->actor($request),
            'partner', $partner->id, $before, $this->invoicePayload($partner), null, $request->ip());

        return response()->json(['data' => $this->invoicePayload($partner), 'message' => 'انحفظت إعدادات الفواتير.']);
    }

    /** A family's tax status. Only the owner sets it; the cashier never does. Applies to that family's NEW invoices only. */
    public function familyTax(Request $request, int $family): JsonResponse
    {
        $partner = $this->partner($request, ['owner']);
        $f = \App\Models\PartnerFamily::query()->where('partner_account_id', $partner->id)->findOrFail($family);
        $d = $request->validate(['tax_status' => ['required', 'in:unregistered,registered,review'],
            'vat_number' => ['nullable', 'required_if:tax_status,registered', 'regex:/^3\d{13}3$/']]);
        $before = ['tax_status' => $f->tax_status, 'vat_number' => $f->vat_number];
        $f->forceFill(['tax_status' => $d['tax_status'], 'vat_number' => $d['tax_status'] === 'registered' ? $d['vat_number'] : $f->vat_number])->save();
        app(\App\Services\Partners\PartnerFinanceAuditor::class)->log($partner->id, 'family.tax_status_changed', $this->actor($request),
            'family', $f->id, $before, ['tax_status' => $f->tax_status, 'vat_number' => $f->vat_number], null, $request->ip());

        return response()->json(['data' => ['id' => $f->id, 'tax_status' => $f->tax_status, 'vat_number' => $f->vat_number],
            'message' => 'انحفظت الحالة الضريبية للأسرة، وتطبق على فواتيرها الجديدة فقط.']);
    }

    private function invoicePayload(PartnerAccount $p): array
    {
        $s = \App\Services\Partners\PartnerAgencyInvoiceService::settings($p);

        return ['name' => $s['name'], 'logo' => $s['logo'], 'legal_name' => $p->legal_name, 'cr_number' => $p->cr_number, 'phone' => $p->invoice_phone,
            'address' => $p->invoice_address, 'thanks' => $p->invoice_thanks, 'refund_policy' => $p->invoice_refund_policy,
            'families' => \App\Models\PartnerFamily::query()->where('partner_account_id', $p->id)->orderBy('store_name')
                ->get(['id', 'partner_account_id', 'store_name', 'owner_name', 'fl_number', 'tax_status', 'vat_number'])
                // Read-only review: the seller data and the signed agency contract printed on that family's invoices.
                ->map(fn ($f) => $f->toArray() + ['contract_number' => app(\App\Services\Partners\PartnerTradeService::class)->contractFor($f)?->contract_number])
                ->all()];
    }

    private function settingsPayload(PartnerAccount $p): array
    {
        return ['min_withdrawal' => (float) $p->min_withdrawal, 'wait_days' => (int) $p->withdrawal_wait_days,
            'cash_enabled' => (bool) $p->withdrawal_cash_enabled, 'bank_enabled' => (bool) $p->withdrawal_bank_enabled,
            'notifications' => (bool) $p->withdrawal_notifications];
    }

    private function pdf(PartnerSettlementRequest $r): Response
    {
        return response($this->receipts->pdf($r), 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$r->number.'.pdf"']);
    }

    private function partner(Request $request, array $roles): PartnerAccount
    {
        return app(PartnerAccess::class)->require($request->user(), $roles)[0];
    }

    private function actor(Request $request): array
    {
        return ['type' => 'partner', 'id' => $request->user()->id, 'name' => $request->user()->name];
    }

    private function family(Request $request): PartnerFamily
    {
        return $request->attributes->get('partner_family');
    }
}
