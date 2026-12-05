<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\PartnerAccount;
use App\Models\PartnerFamily;
use App\Models\PartnerFamilyProduct;
use App\Models\PartnerSale;
use App\Models\PartnerSupplyRequest;
use App\Services\Partners\PartnerAccountService;
use App\Services\Partners\PartnerTradeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Partner side of its families' trade: products (also added on a family's behalf), supply receiving,
 * selling with one agency invoice per family, and the sales record. Owner only, scoped to the partner.
 */
class PartnerTradeController extends Controller
{
    public function __construct(
        private readonly PartnerAccountService $partners,
        private readonly PartnerTradeService $trade,
    ) {}

    public function products(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        $familyId = $request->integer('family_id') ?: null;
        $rows = PartnerFamilyProduct::query()->where('partner_account_id', $partner->id)
            ->when($familyId, fn ($q) => $q->where('partner_family_id', $familyId))
            ->orderBy('partner_family_id')->orderBy('name')->limit(1000)->get();

        return response()->json(['data' => $rows->map(fn ($p) => $this->trade->productPayload($p))->values()]);
    }

    public function storeProduct(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        $data = $this->productInput($request, true);
        $family = PartnerFamily::query()->whereKey($data['family_id'])->where('partner_account_id', $partner->id)->firstOrFail();
        $p = $this->trade->saveProduct($family, $data, $request->file('image'), 'partner');

        return response()->json(['data' => $this->trade->productPayload($p)], 201);
    }

    public function updateProduct(Request $request, int $product): JsonResponse
    {
        $partner = $this->partner($request);
        $row = PartnerFamilyProduct::query()->whereKey($product)->where('partner_account_id', $partner->id)->firstOrFail();
        $data = $this->productInput($request, false);
        $family = PartnerFamily::query()->findOrFail($row->partner_family_id);
        $p = $this->trade->saveProduct($family, $data, $request->file('image'), 'partner', $row);

        return response()->json(['data' => $this->trade->productPayload($p)]);
    }

    public function supply(Request $request): JsonResponse
    {
        $partner = $this->partner($request, 'supply');
        $status = $request->query('status');
        $rows = PartnerSupplyRequest::query()->with('items')->where('partner_account_id', $partner->id)
            ->when(in_array($status, ['pending', 'received', 'rejected'], true), fn ($q) => $q->where('status', $status))
            ->orderByRaw("case when status = 'pending' then 0 else 1 end")->latest('id')->limit(200)->get();

        return response()->json(['data' => $rows->map(fn ($r) => $this->trade->supplyPayload($r))->values()]);
    }

    public function receive(Request $request, int $supply): JsonResponse
    {
        $partner = $this->partner($request, 'supply');
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.id' => ['required', 'integer'],
            'items.*.accepted' => ['required', 'integer', 'min:0', 'max:100000'],
            'items.*.rejected' => ['required', 'integer', 'min:0', 'max:100000'],
            'items.*.reason' => ['nullable', 'string', 'max:200'],
            'publish_online' => ['sometimes', 'boolean'],
        ], ['required' => 'هذا الحقل مطلوب.', 'integer' => 'رقم غير صحيح.']);
        $r = $this->trade->receive($partner, $supply, $data['items'], $request->user()->id);
        $message = 'تم الاعتماد: المقبول دخل المخزون ويطلع في الكاشير، والأسرة توصلها النتيجة.';
        // The stock keeper decides whether the approved product also shows in the online store.
        // Publishing online is its own job: the owner, or an employee allowed to approve the online store.
        $canPublish = $this->partners->forUser($request->user()) !== null
            || \App\Services\App\CashierStaffService::partnerForStaff($request->user(), 'online')?->id === $partner->id;
        if ($request->boolean('publish_online') && $canPublish) {
            $ids = $r->items()->where('qty_accepted', '>', 0)->pluck('partner_family_product_id')->unique()->values()->all();
            if ($ids !== [] && app(\App\Services\Partners\PartnerSettings::class)->financeV2Enabled()) {
                $out = app(\App\Services\Partners\PartnerOnlineCatalogService::class)->setOnline($partner, $ids, true,
                    ['type' => 'partner', 'id' => $request->user()->id, 'name' => $request->user()->name], $request->ip());
                $message .= ' وانعرض في المتجر: '.count($out['published']).($out['refused'] ? ' • ما انعرض: '.implode('، ', $out['refused']) : '');
            } elseif ($ids !== []) {
                $message .= ' العرض في المتجر الإلكتروني يتفعّل بعد تفعيل الميزة من الإدارة.';
            }
        }

        return response()->json(['data' => $this->trade->supplyPayload($r->load('items')), 'message' => $message]);
    }

    public function rejectSupply(Request $request, int $supply): JsonResponse
    {
        $partner = $this->partner($request, 'supply');
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300']], ['reason.required' => 'اكتب سبب الرفض.']);
        $r = $this->trade->rejectSupply($partner, $supply, $data['reason'], $request->user()->id);

        return response()->json(['data' => $this->trade->supplyPayload($r->load('items'))]);
    }

    /** What the cashier can sell: in-stock products of active families with a signed agency contract. */
    public function sellable(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        $families = PartnerFamily::query()->where('partner_account_id', $partner->id)->where('status', 'active')->get();
        $out = [];
        foreach ($families as $f) {
            $contract = $this->trade->contractFor($f);
            $products = PartnerFamilyProduct::query()->where('partner_family_id', $f->id)->where('is_active', true)
                ->where('stock', '>', 0)->orderBy('name')->get();
            if ($products->isEmpty()) {
                continue;
            }
            $out[] = [
                'family' => ['id' => $f->id, 'store_name' => $f->store_name, 'fl_number' => $f->fl_number],
                'contract_number' => $contract?->contract_number,
                'can_sell' => $contract !== null,
                'products' => $products->map(fn ($p) => $this->trade->productPayload($p, false))->values(),
            ];
        }

        return response()->json(['data' => $out]);
    }

    public function sell(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        $data = $request->validate([
            'family_id' => ['required', 'integer'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:10000'],
            'payment_method' => ['required', 'in:cash,card,transfer,apple_pay,other'],
        ], ['required' => 'هذا الحقل مطلوب.', 'payment_method.in' => 'طريقة الدفع غير صحيحة.']);
        $sale = $this->trade->sell($partner, (int) $data['family_id'], $data['items'], $data['payment_method'], $request->user());

        return response()->json(['data' => $this->trade->salePayload($sale), 'message' => 'تمت الفاتورة.'], 201);
    }

    public function sales(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        $familyId = $request->integer('family_id') ?: null;
        $rows = PartnerSale::query()->with('items')->where('partner_account_id', $partner->id)
            ->when($familyId, fn ($q) => $q->where('partner_family_id', $familyId))->latest('id')->limit(300)->get();

        return response()->json([
            'data' => $rows->map(fn ($s) => $this->trade->salePayload($s))->values(),
            'total' => (float) $rows->sum('total'),
        ]);
    }

    public function sale(Request $request, int $sale): JsonResponse
    {
        $partner = $this->partner($request);
        $row = PartnerSale::query()->with('items')->whereKey($sale)->where('partner_account_id', $partner->id)->firstOrFail();

        return response()->json(['data' => $this->trade->salePayload($row)]);
    }

    private function productInput(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'family_id' => [$creating ? 'required' : 'prohibited', 'integer'],
            'name' => [$req, 'string', 'min:2', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:600'],
            'price' => [$req, 'numeric', 'min:0.5', 'max:100000'],
            'is_active' => ['sometimes', 'boolean'],
            'image' => ['sometimes', 'nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:400'],
        ], [
            'required' => 'هذا الحقل مطلوب.', 'min' => 'القيمة قصيرة أو صغيرة.', 'max' => 'القيمة كبيرة.',
            'numeric' => 'السعر رقم.', 'image.mimes' => 'الصورة لازم تكون PNG أو JPG أو WEBP.',
            'image.max' => 'حجم الصورة لازم يكون أقل من 400 كيلوبايت.',
        ]);
    }

    private function partner(Request $request, ?string $staffPermission = null): PartnerAccount
    {
        $partner = $this->partners->forUser($request->user())
            ?? ($staffPermission ? \App\Services\App\CashierStaffService::partnerForStaff($request->user(), $staffPermission) : null);
        abort_unless($partner !== null, 403, 'هذه الصفحة لحسابات الشركاء فقط.');
        abort_if($partner->status === 'suspended', 403, 'حساب الشريك موقوف من إدارة زاد سينك.');

        return $partner;
    }
}
