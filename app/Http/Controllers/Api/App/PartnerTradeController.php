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
                'products' => $products->map(fn ($p) => $this->trade->productPayload($p, true))->values(),
            ];
        }

        $store = $this->partnerStore($partner);

        return response()->json(['data' => $out, 'meta' => [
            'company_invoice' => ! empty($store?->vat_number), 'partner_vat_number' => $store?->vat_number ?: null,
            'merged_return_minutes' => (int) ($partner->merged_return_minutes ?? 20),
        ]]);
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
        ] + PartnerCashierGoodsController::CUSTOMER_RULES, ['required' => 'هذا الحقل مطلوب.', 'payment_method.in' => 'طريقة الدفع غير صحيحة.']
            + PartnerCashierGoodsController::CUSTOMER_MESSAGES);
        $sale = $this->trade->sell($partner, (int) $data['family_id'], $data['items'], $data['payment_method'], $request->user(), null,
            array_intersect_key($data, PartnerCashierGoodsController::CUSTOMER_RULES));
        $payload = $this->trade->salePayload($sale);
        $sales = app(\App\Services\Partners\PartnerCashierSalesService::class);

        return response()->json(['data' => $payload + $sales->customerExtras($this->partnerStore($partner), $data['customer_phone'] ?? null, (float) $sale->total,
            $sale->invoice_number, (string) $payload['public_url'], $data['customer_name'] ?? null, $sales->shopName($partner)), 'message' => 'تمت الفاتورة.'], 201);
    }

    // The same «دمج لعميل واحد», «فاتورة شركة» and «ملفات المراجعة» as the cashier, for the partner's own account.

    public function sellMerged(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:200'], 'items.*.product_id' => ['required', 'integer'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:10000'], 'payment_method' => ['required', 'in:cash,card,transfer,apple_pay,other'],
        ] + PartnerCashierGoodsController::CUSTOMER_RULES, PartnerCashierGoodsController::CUSTOMER_MESSAGES);
        $sales = app(\App\Services\Partners\PartnerCashierSalesService::class);
        $store = $this->partnerStore($partner);
        $r = $sales->sellMerged($partner, $store, $data['items'], $data['payment_method'], $request->user(), null,
            array_intersect_key($data, PartnerCashierGoodsController::CUSTOMER_RULES));
        $payload = $sales->mergedPayload($partner, $r['merged'], false);

        return response()->json(['data' => $payload + $sales->customerExtras($store, $data['customer_phone'] ?? null, (float) $r['merged']->total,
            $r['merged']->number, $payload['public_url'], $data['customer_name'] ?? null, $sales->shopName($partner)),
            'message' => 'تم البيع: '.count($payload['invoices']).' فواتير للأسر وإيصال مجمّع للعميل.'], 201);
    }

    public function sellCompany(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        $store = $this->partnerStore($partner);
        abort_if($store === null, 404, 'ما لقينا متجر الشريك.');
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:200'], 'items.*.product_id' => ['required', 'integer'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:10000'], 'payment_method' => ['required', 'in:cash,card,transfer,apple_pay,other'],
            'customer_name' => ['required', 'string', 'min:2', 'max:120'], 'customer_vat_number' => ['nullable', 'regex:/^3\d{13}3$/'],
            'customer_phone' => ['nullable', 'string', 'max:20'], 'customer_street' => ['nullable', 'string', 'max:120'],
            'customer_building' => ['nullable', 'string', 'max:10'], 'customer_district' => ['nullable', 'string', 'max:120'],
            'customer_city' => ['nullable', 'string', 'max:80'], 'customer_postal' => ['nullable', 'string', 'max:10'],
        ], ['customer_name.required' => 'اكتب اسم الشركة أو المؤسسة.'] + PartnerCashierGoodsController::CUSTOMER_MESSAGES);
        $r = app(\App\Services\Partners\PartnerCashierSalesService::class)->sellCompany($partner, $store, $data['items'], $data['payment_method'],
            $request->user(), null, $data, []);
        $receipts = app(\App\Services\SaleReceiptService::class);
        $growth = app(\App\Services\App\CashierGrowthService::class);
        $loyalty = $growth->ready() ? $growth->applySale($store, $r['receipt'], null) : null;
        $payload = $receipts->payload($r['receipt']);

        return response()->json(['data' => $payload + ['loyalty' => $loyalty, 'order' => null,
            'whatsapp' => $growth->whatsappMessage($store, $r['receipt'], $payload['url'], $loyalty),
            'family_invoices' => $r['sales']->map(fn ($s) => ['id' => $s->id, 'invoice_number' => $s->invoice_number, 'family' => ((array) $s->seller)['store_name'] ?? ''])->values()],
            'message' => 'صدرت فاتورة الشركة باسمك ورقمك الضريبي.'], 201);
    }

    public function mergedIndex(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        $sales = app(\App\Services\Partners\PartnerCashierSalesService::class);
        $q = trim((string) $request->query('q', ''));
        $rows = \Illuminate\Support\Facades\DB::table('partner_merged_receipts')->where('partner_account_id', $partner->id)
            ->when($q !== '', fn ($x) => $x->where('number', 'like', '%'.strtoupper($q).'%'))->orderByDesc('id')->limit(100)->get();

        return response()->json(['data' => $rows->map(fn ($m) => ['id' => $m->id, 'number' => $m->number, 'total' => (float) $m->total,
            'cashier_name' => $m->cashier_name, 'customer_name' => $m->customer_name, 'invoices' => count(json_decode((string) $m->sale_ids, true) ?: []),
            'created_at' => \Illuminate\Support\Carbon::parse($m->created_at)->toIso8601String(),
            'can_return' => now()->lessThanOrEqualTo($sales->returnDeadline($partner, $m))])->values()]);
    }

    public function mergedShow(Request $request, string $key): JsonResponse
    {
        $partner = $this->partner($request);
        $sales = app(\App\Services\Partners\PartnerCashierSalesService::class);

        return response()->json(['data' => $sales->mergedPayload($partner, $sales->findMerged($partner, $key))]);
    }

    public function mergedReturn(Request $request, int $merged): JsonResponse
    {
        $partner = $this->partner($request);
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:200'], 'items.*.sale_item_id' => ['required', 'integer'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:10000'], 'items.*.condition' => ['required', 'in:resellable,damaged,expired'],
            'reason' => ['required', 'string', 'min:3', 'max:300'], 'refund_method' => ['required', 'in:cash,card,transfer,apple_pay,other'],
            'idempotency_key' => ['nullable', 'string', 'max:40'],
        ], ['reason.required' => 'اكتب سبب المرتجع.', 'items.*.condition.in' => 'حدد حالة المنتج.']);
        $sales = app(\App\Services\Partners\PartnerCashierSalesService::class);
        $m = $sales->findMerged($partner, (string) $merged);
        $notes = $sales->returnMerged($partner, $m, $data['items'], $data['reason'], $data['refund_method'], $data['idempotency_key'] ?? null,
            ['type' => 'partner', 'id' => $request->user()?->id, 'name' => $request->user()?->name], $request->ip());
        $returns = app(\App\Services\Partners\PartnerReturnService::class);

        return response()->json(['data' => ['credit_notes' => array_map(fn ($n) => $returns->payload($n), $notes), 'merged' => $sales->mergedPayload($partner, $m)],
            'message' => 'تم المرتجع: '.count($notes).' إشعار دائن على فواتير الأسر.'], 201);
    }

    private function partnerStore(PartnerAccount $partner): ?\App\Models\Store
    {
        return $partner->productive_family_id ? \App\Models\Store::query()->where('productive_family_id', $partner->productive_family_id)->first() : null;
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
