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

        return response()->json(['data' => ['minimum' => PartnerWithdrawalService::minimum($partner),
            'requests' => $this->withdrawals->partnerList($partner, $request->query('status'))]]);
    }

    public function approve(Request $request, int $withdrawal): JsonResponse
    {
        $partner = $this->partner($request, ['owner']);
        $r = $this->withdrawals->approve($partner, $withdrawal, $this->actor($request), $request->input('pin'), $request->ip());

        return response()->json(['data' => $this->withdrawals->payload($r, true), 'message' => 'انعتمد الطلب. الحين اصرف المبلغ.']);
    }

    public function reject(Request $request, int $withdrawal): JsonResponse
    {
        $partner = $this->partner($request, ['owner']);
        $d = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300']], ['reason.required' => 'اكتب سبب الرفض.']);
        $r = $this->withdrawals->reject($partner, $withdrawal, $d['reason'], $this->actor($request), $request->ip());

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

    public function settings(Request $request): JsonResponse
    {
        $partner = $this->partner($request, ['owner']);
        $d = $request->validate(['min_withdrawal' => ['required', 'numeric', 'min:1', 'max:100000']]);
        $before = (float) $partner->min_withdrawal;
        $partner->forceFill(['min_withdrawal' => round((float) $d['min_withdrawal'], 2)])->save();
        app(\App\Services\Partners\PartnerFinanceAuditor::class)->log($partner->id, 'withdrawal.minimum_changed', $this->actor($request),
            'partner', $partner->id, ['min_withdrawal' => $before], ['min_withdrawal' => (float) $partner->min_withdrawal], null, $request->ip());

        return response()->json(['data' => ['minimum' => (float) $partner->min_withdrawal], 'message' => 'انحفظ الحد الأدنى للسحب.']);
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
