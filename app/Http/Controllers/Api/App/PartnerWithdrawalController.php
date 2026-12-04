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
        ], ['method.required' => 'اختاري طريقة الاستلام.', 'signature.required' => 'وقّعي على الطلب.']);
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
