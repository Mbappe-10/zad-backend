<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\PartnerAccount;
use App\Models\PartnerFamily;
use App\Models\PartnerFamilyProduct;
use App\Services\App\CashierStaffService;
use App\Services\Partners\PartnerCashierSalesService;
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
        private readonly PartnerCashierSalesService $sales,
    ) {}

    /** The customer fields every sale may carry, like كاشير زاد برو. */
    public const CUSTOMER_RULES = [
        'customer_phone' => ['nullable', 'string', 'max:20'],
        'customer_name' => ['nullable', 'string', 'max:120'],
        'customer_vat_number' => ['nullable', 'regex:/^3\d{13}3$/'],
    ];

    public const CUSTOMER_MESSAGES = ['customer_vat_number.regex' => 'رقم العميل الضريبي ١٥ رقم، يبدأ بـ 3 وينتهي بـ 3.'];

    public function index(Request $request): JsonResponse
    {
        [$partner, $ctx] = $this->context($request);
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

        $store = $ctx->store;

        return response()->json(['data' => $out, 'meta' => [
            // «فاتورة شركة» shows only for a VAT-registered partner.
            'company_invoice' => ! empty($store->vat_number),
            'partner_vat_number' => $store->vat_number ?: null,
            'merged_return_minutes' => (int) ($partner->merged_return_minutes ?? 20),
        ]]);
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
        ] + self::CUSTOMER_RULES, ['required' => 'هذا الحقل مطلوب.', 'payment_method.in' => 'طريقة الدفع غير صحيحة.'] + self::CUSTOMER_MESSAGES);
        $name = $ctx->staff?->name ?: $request->user()?->name;
        $sale = $this->trade->sell($partner, (int) $data['family_id'], $data['items'], $data['payment_method'], $request->user(), $name,
            array_intersect_key($data, self::CUSTOMER_RULES));
        if ($shift = $this->staff->openShift($ctx)) {
            $sale->forceFill(['cashier_shift_id' => $shift->id])->save(); // the real cashier shift, for its closing
        }
        $payload = $this->trade->salePayload($sale);

        return response()->json(['data' => $payload + $this->sales->customerExtras($ctx->store, $data['customer_phone'] ?? null, (float) $sale->total,
            $sale->invoice_number, (string) $payload['public_url'], $data['customer_name'] ?? null, $this->sales->shopName($partner)), 'message' => 'تمت الفاتورة.'], 201);
    }

    /** «دمج لعميل واحد»: products from several families, one official invoice per family, one receipt for the customer. */
    public function sellMerged(Request $request): JsonResponse
    {
        [$partner, $ctx] = $this->context($request);
        abort_unless($ctx->can('sell'), 403, 'ما عندك صلاحية البيع.');
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:10000'],
            'payment_method' => ['required', 'in:cash,card,transfer,apple_pay,other'],
        ] + self::CUSTOMER_RULES, ['required' => 'هذا الحقل مطلوب.', 'payment_method.in' => 'طريقة الدفع غير صحيحة.'] + self::CUSTOMER_MESSAGES);
        $name = $ctx->staff?->name ?: $request->user()?->name;
        $r = $this->sales->sellMerged($partner, $ctx->store, $data['items'], $data['payment_method'], $request->user(), $name,
            array_intersect_key($data, self::CUSTOMER_RULES));
        if ($shift = $this->staff->openShift($ctx)) {
            foreach ($r['sales'] as $sale) {
                $sale->forceFill(['cashier_shift_id' => $shift->id])->save();
            }
        }
        $payload = $this->sales->mergedPayload($partner, $r['merged'], false);

        return response()->json(['data' => $payload + $this->sales->customerExtras($ctx->store, $data['customer_phone'] ?? null, (float) $r['merged']->total,
            $r['merged']->number, $payload['public_url'], $data['customer_name'] ?? null, $this->sales->shopName($partner)),
            'message' => 'تم البيع: '.count($payload['invoices']).' فواتير للأسر وإيصال مجمّع للعميل.'], 201);
    }

    /** «فاتورة شركة»: one tax invoice in the partner's name and VAT number. */
    public function sellCompany(Request $request): JsonResponse
    {
        [$partner, $ctx] = $this->context($request);
        abort_unless($ctx->can('sell'), 403, 'ما عندك صلاحية البيع.');
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:10000'],
            'payment_method' => ['required', 'in:cash,card,transfer,apple_pay,other'],
            'customer_name' => ['required', 'string', 'min:2', 'max:120'],
            'customer_vat_number' => ['nullable', 'regex:/^3\d{13}3$/'],
            'customer_phone' => ['nullable', 'string', 'max:20'],
            'customer_street' => ['nullable', 'string', 'max:120'],
            'customer_building' => ['nullable', 'string', 'max:10'],
            'customer_district' => ['nullable', 'string', 'max:120'],
            'customer_city' => ['nullable', 'string', 'max:80'],
            'customer_postal' => ['nullable', 'string', 'max:10'],
        ], ['customer_name.required' => 'اكتب اسم الشركة أو المؤسسة.'] + self::CUSTOMER_MESSAGES);
        $shift = $this->staff->openShift($ctx);
        $actor = $ctx->staff ? ['cashier_staff_id' => $ctx->staff->id, 'cashier_shift_id' => $shift?->id, 'staff_name' => $ctx->staff->name,
            'cashier_device_id' => $ctx->device?->id] : [];
        $name = $ctx->staff?->name ?: $request->user()?->name;
        $r = $this->sales->sellCompany($partner, $ctx->store, $data['items'], $data['payment_method'], $request->user(), $name, $data, $actor);
        if ($shift) {
            foreach ($r['sales'] as $sale) {
                $sale->forceFill(['cashier_shift_id' => $shift->id])->save();
            }
        }
        $receipts = app(\App\Services\SaleReceiptService::class);
        $growth = app(\App\Services\App\CashierGrowthService::class);
        $loyalty = $growth->ready() ? $growth->applySale($ctx->store, $r['receipt'], null) : null;
        $payload = $receipts->payload($r['receipt']);

        return response()->json(['data' => $payload + ['loyalty' => $loyalty, 'order' => null,
            'whatsapp' => $growth->whatsappMessage($ctx->store, $r['receipt'], $payload['url'], $loyalty),
            'family_invoices' => $r['sales']->map(fn ($s) => ['id' => $s->id, 'invoice_number' => $s->invoice_number, 'family' => ((array) $s->seller)['store_name'] ?? ''])->values()],
            'message' => 'صدرت فاتورة الشركة باسمك ورقمك الضريبي.'], 201);
    }

    /** «ملفات المراجعة»: merged receipts, newest first, by number or day. */
    public function mergedIndex(Request $request): JsonResponse
    {
        [$partner] = $this->context($request);
        $q = trim((string) $request->query('q', ''));
        $day = $request->query('date');
        $rows = \Illuminate\Support\Facades\DB::table('partner_merged_receipts')->where('partner_account_id', $partner->id)
            ->when($q !== '', fn ($x) => $x->where('number', 'like', '%'.strtoupper($q).'%'))
            ->when(is_string($day) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $day), function ($x) use ($day) {
                $from = \Illuminate\Support\Carbon::parse($day, 'Asia/Riyadh')->startOfDay()->utc();

                return $x->whereBetween('created_at', [$from, $from->copy()->addDay()]);
            })
            ->orderByDesc('id')->limit(100)->get();

        return response()->json(['data' => $rows->map(fn ($m) => [
            'id' => $m->id, 'number' => $m->number, 'total' => (float) $m->total, 'cashier_name' => $m->cashier_name,
            'customer_name' => $m->customer_name, 'invoices' => count(json_decode((string) $m->sale_ids, true) ?: []),
            'created_at' => \Illuminate\Support\Carbon::parse($m->created_at)->toIso8601String(),
            'can_return' => now()->lessThanOrEqualTo($this->sales->returnDeadline($partner, $m)),
        ])->values()]);
    }

    public function mergedShow(Request $request, string $key): JsonResponse
    {
        [$partner] = $this->context($request);

        return response()->json(['data' => $this->sales->mergedPayload($partner, $this->sales->findMerged($partner, $key))]);
    }

    /** A return made with the merged receipt: one credit note on each family invoice it touches. */
    public function mergedReturn(Request $request, int $merged): JsonResponse
    {
        [$partner, $ctx] = $this->context($request);
        abort_unless($ctx->can('refund'), 403, 'ما عندك صلاحية المرتجع.');
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.sale_item_id' => ['required', 'integer'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:10000'],
            'items.*.condition' => ['required', 'in:resellable,damaged,expired'],
            'reason' => ['required', 'string', 'min:3', 'max:300'],
            'refund_method' => ['required', 'in:cash,card,transfer,apple_pay,other'],
            'idempotency_key' => ['nullable', 'string', 'max:40'],
        ], ['reason.required' => 'اكتب سبب المرتجع.', 'items.required' => 'اختر منتجاً واحداً على الأقل.', 'items.*.condition.in' => 'حدد حالة المنتج.']);
        $m = $this->sales->findMerged($partner, (string) $merged);
        $notes = $this->sales->returnMerged($partner, $m, $data['items'], $data['reason'], $data['refund_method'], $data['idempotency_key'] ?? null, [
            'type' => $ctx->isOwner() ? 'partner' : 'staff', 'id' => $ctx->staff?->id ?? $request->user()?->id,
            'name' => $ctx->staff?->name ?: $request->user()?->name,
        ], $request->ip());
        if ($shift = $this->staff->openShift($ctx)) {
            foreach ($notes as $n) {
                if ($n->cashier_shift_id === null && $n->wasRecentlyCreated) {
                    $n->forceFill(['cashier_shift_id' => $shift->id])->save();
                }
            }
        }
        $returns = app(\App\Services\Partners\PartnerReturnService::class);

        return response()->json(['data' => ['credit_notes' => array_map(fn ($n) => $returns->payload($n), $notes),
            'merged' => $this->sales->mergedPayload($partner, $m)],
            'message' => 'تم المرتجع: '.count($notes).' إشعار دائن على فواتير الأسر.'], 201);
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
