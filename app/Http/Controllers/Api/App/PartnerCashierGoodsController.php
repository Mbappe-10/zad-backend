<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\PartnerAccount;
use App\Models\PartnerFamily;
use App\Models\PartnerFamilyProduct;
use App\Services\App\CashierStaffService;
use App\Services\Partners\PartnerTradeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The partner's cashier (owner, an employee's own account, or a linked shop device after the PIN)
 * sells its families' products: one agency invoice per family, under the employee's name.
 */
class PartnerCashierGoodsController extends Controller
{
    public function __construct(
        private readonly CashierStaffService $staff,
        private readonly PartnerTradeService $trade,
    ) {}

    public function index(Request $request): JsonResponse
    {
        [$partner] = $this->context($request);
        $out = [];
        foreach (PartnerFamily::query()->where('partner_account_id', $partner->id)->where('status', 'active')->get() as $f) {
            $products = PartnerFamilyProduct::query()->where('partner_family_id', $f->id)->where('is_active', true)
                ->where('stock', '>', 0)->orderBy('name')->get();
            if ($products->isEmpty()) {
                continue;
            }
            $contract = $this->trade->contractFor($f);
            $out[] = [
                'family' => ['id' => $f->id, 'store_name' => $f->store_name, 'fl_number' => $f->fl_number],
                'contract_number' => $contract?->contract_number,
                'can_sell' => $contract !== null,
                // With the picture: the cashier is signed in, so unpublished products' images stay private.
                'products' => $products->map(fn ($p) => $this->trade->productPayload($p, true))->values(),
            ];
        }

        return response()->json(['data' => $out]);
    }

    public function sell(Request $request): JsonResponse
    {
        [$partner, $ctx] = $this->context($request);
        abort_unless($ctx->can('sell'), 403, 'ما عندك صلاحية البيع.');
        $data = $request->validate([
            'family_id' => ['required', 'integer'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:10000'],
            'payment_method' => ['required', 'in:cash,card,transfer,apple_pay,other'],
        ], ['required' => 'هذا الحقل مطلوب.', 'payment_method.in' => 'طريقة الدفع غير صحيحة.']);
        $name = $ctx->staff?->name ?: $request->user()?->name;
        $sale = $this->trade->sell($partner, (int) $data['family_id'], $data['items'], $data['payment_method'], $request->user(), $name);
        if ($shift = $this->staff->openShift($ctx)) {
            $sale->forceFill(['cashier_shift_id' => $shift->id])->save(); // the real cashier shift, for its closing
        }

        return response()->json(['data' => $this->trade->salePayload($sale), 'message' => 'تمت الفاتورة.'], 201);
    }

    /** @return array{0: PartnerAccount, 1: \App\Services\App\CashierContext} */
    private function context(Request $request): array
    {
        $ctx = $this->staff->resolve($request);
        $partner = PartnerAccount::query()->where('productive_family_id', $ctx->store->productive_family_id)->first();
        abort_unless($partner !== null, 404, 'هذا الكاشير مو لحساب شريك.');
        abort_if($partner->status === 'suspended', 403, 'حساب الشريك موقوف.');

        return [$partner, $ctx];
    }
}
