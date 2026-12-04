<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\PartnerAccount;
use App\Models\PartnerReturn;
use App\Models\PartnerSale;
use App\Services\App\CashierStaffService;
use App\Services\Partners\PartnerAccountService;
use App\Services\Partners\PartnerReturnService;
use App\Services\Partners\PartnerTradeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Returns on agency invoices, from the partner's dashboard (owner) or the cashier
 * (owner, an employee's own account or a linked device, with the «refund» permission).
 */
class PartnerReturnsController extends Controller
{
    public function __construct(
        private readonly PartnerReturnService $returns,
        private readonly PartnerTradeService $trade,
        private readonly PartnerAccountService $partners,
        private readonly CashierStaffService $staff,
    ) {}

    // ---- partner dashboard (owner session)

    public function returnable(Request $request, int $sale): JsonResponse
    {
        $partner = $this->owner($request);

        return response()->json(['data' => $this->invoice($partner, $sale)]);
    }

    public function store(Request $request, int $sale): JsonResponse
    {
        $partner = $this->owner($request);

        return $this->create($request, $partner, $sale, ['type' => 'partner', 'id' => $request->user()->id, 'name' => $request->user()->name]);
    }

    public function index(Request $request): JsonResponse
    {
        $partner = $this->owner($request);
        $rows = PartnerReturn::query()->with('items')->where('partner_account_id', $partner->id)
            ->when($request->integer('family_id'), fn ($q, $id) => $q->where('partner_family_id', $id))
            ->latest('id')->limit(300)->get();

        return response()->json(['data' => $rows->map(fn ($r) => $this->returns->payload($r))->values()]);
    }

    // ---- cashier (owner / staff account / linked device)

    public function cashierFind(Request $request): JsonResponse
    {
        [$partner, $ctx] = $this->cashier($request);
        abort_unless($ctx->can('refund'), 403, 'ما عندك صلاحية المرتجع.');
        $number = trim((string) $request->query('number'));
        abort_if($number === '', 422, 'اكتب رقم الفاتورة.');
        $sale = PartnerSale::query()->where('partner_account_id', $partner->id)->where('invoice_number', $number)->first();
        abort_unless($sale !== null, 404, 'ما لقينا فاتورة بهذا الرقم.');

        return response()->json(['data' => $this->invoice($partner, $sale->id)]);
    }

    public function cashierStore(Request $request, int $sale): JsonResponse
    {
        [$partner, $ctx] = $this->cashier($request);
        abort_unless($ctx->can('refund'), 403, 'ما عندك صلاحية المرتجع.');

        return $this->create($request, $partner, $sale, [
            'type' => $ctx->isOwner() ? 'partner' : 'staff',
            'id' => $ctx->staff?->id ?? $request->user()?->id,
            'name' => $ctx->staff?->name ?: $request->user()?->name,
        ], $this->staff->openShift($ctx)?->id);
    }

    // ---- shared

    private function invoice(PartnerAccount $partner, int $saleId): array
    {
        $sale = PartnerSale::query()->with('items')->whereKey($saleId)->where('partner_account_id', $partner->id)->firstOrFail();

        return $this->trade->salePayload($sale) + ['returnable' => $this->returns->returnable($sale)];
    }

    private function create(Request $request, PartnerAccount $partner, int $sale, array $actor, ?int $shiftId = null): JsonResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.sale_item_id' => ['required', 'integer'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:10000'],
            'items.*.condition' => ['required', 'in:resellable,damaged,expired'],
            'reason' => ['required', 'string', 'min:3', 'max:300'],
            'refund_method' => ['required', 'in:cash,card,transfer,apple_pay,other'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
        ], [
            'reason.required' => 'اكتب سبب المرتجع.', 'reason.min' => 'وضّح سبب المرتجع.',
            'items.required' => 'اختر منتجاً واحداً على الأقل.', 'items.*.condition.in' => 'حدد حالة المنتج.',
            'refund_method.in' => 'طريقة الاسترداد غير صحيحة.',
        ]);
        $return = $this->returns->create($partner, $sale, $data['items'], $data['reason'], $data['refund_method'],
            $data['idempotency_key'] ?? null, $actor, $request->ip());
        if ($shiftId !== null && $return->cashier_shift_id === null && $return->wasRecentlyCreated) {
            $return->forceFill(['cashier_shift_id' => $shiftId])->save(); // the cashier shift the refund was paid from
        }

        return response()->json(['data' => $this->returns->payload($return), 'message' => 'تم المرتجع بإشعار دائن '.$return->number.'.'], 201);
    }

    private function owner(Request $request): PartnerAccount
    {
        $partner = $this->partners->forUser($request->user());
        abort_unless($partner !== null, 403, 'هذه الصفحة لحسابات الشركاء فقط.');
        abort_if($partner->status === 'suspended', 403, 'حساب الشريك موقوف من إدارة زاد سينك.');

        return $partner;
    }

    /** @return array{0: PartnerAccount, 1: \App\Services\App\CashierContext} */
    private function cashier(Request $request): array
    {
        $ctx = $this->staff->resolve($request);
        $partner = PartnerAccount::query()->where('productive_family_id', $ctx->store->productive_family_id)->first();
        abort_unless($partner !== null, 404, 'هذا الكاشير مو لحساب شريك.');
        abort_if($partner->status === 'suspended', 403, 'حساب الشريك موقوف.');

        return [$partner, $ctx];
    }
}
