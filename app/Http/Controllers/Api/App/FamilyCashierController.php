<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\AppProfile;
use App\Models\Product;
use App\Models\SaleReceipt;
use App\Models\Store;
use App\Services\App\CashierZadService;
use App\Services\SaleReceiptService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The family's own cashier. Direct sales are paid to the family (cash, network,
 * transfer…); Zad Sync takes no commission on them and only issues the receipt.
 */
class FamilyCashierController extends Controller
{
    private const TZ = 'Asia/Riyadh';

    public function __construct(
        private readonly CashierZadService $cashier,
        private readonly SaleReceiptService $receipts,
        private readonly \App\Services\App\CashierStaffService $staffService,
    ) {}

    public function status(Request $request): JsonResponse
    {
        $store = $this->store($request);
        $trialStarted = null;
        if ($this->ctx($request)->isOwner() && $this->ctx($request)->device === null && $store->productiveFamily) {
            $trialStarted = $this->cashier->startTrialIfEligible($store->productiveFamily);
        }
        $entitlement = $this->cashier->entitlement($store->productiveFamily);
        $settings = $this->cashier->settings();

        return response()->json(['data' => $entitlement + [
            'feature_labels' => array_map(fn ($f) => $f['label'], $settings['features']),
            'pro_features' => array_keys(array_filter($settings['features'], fn ($f) => $f['pro'] && ! $f['basic'])),
            'plan_name' => $settings['name'],
            'description' => $settings['description'],
            'today' => $this->dayTotals($store, now(self::TZ)),
            'me' => CashierStaffController::me($this->ctx($request)),
            'shift' => ($shift = $this->staffService->openShift($this->ctx($request))) ? $this->staffService->shiftPayload($shift) : null,
            'staff_enabled' => $this->staffService->ready() && $this->staffService->enabled($store),
            'tax' => app(\App\Services\App\StoreTaxService::class)->payload($store),
            'zatca_active' => app(\App\Services\App\ZatcaService::class)->activeUnit($store) !== null,
            'support_whatsapp' => \App\Services\App\CashierGrowthService::supportWhatsapp(),
            // «كاشير مستقل»: account management and sign-out live in the cashier itself.
            'cashier_only' => \App\Services\App\CashierAccountService::isCashierOnly($store),
            // New features this shop may use now (see FeatureRollout).
            'credit_book' => app(\App\Services\App\CashierCreditService::class)->usable($store),
            'bazaar' => app(\App\Services\App\CashierBazaarService::class)->usable($store),
            'daily_cook' => app(\App\Services\App\CashierDailyCookService::class)->open($store),
            'bulk_book' => app(\App\Services\App\CashierBulkService::class)->usable($store),
            'new_features' => app(\App\Services\App\FeatureRollout::class)->openFor($store),
            // What this server can do for the sale screen; an older one does not say.
            'sale_tools' => $this->isPartner($store) ? [] : array_merge(['customers', 'final_price', 'delivery', 'note'], app(\App\Services\App\CashierCourierService::class)->open($store) ? ['courier'] : []),
            'owner_title' => \App\Support\OwnerTitle::key($store),
            'couriers' => app(\App\Services\App\CashierCourierService::class)->usable($store),
            // Whose unfinished cart is kept on the device: this shop and this person, nobody else.
            'draft_key' => substr(hash('sha256', $store->id.'|'.($this->ctx($request)->staff?->id ?? 'owner')), 0, 16),
            'credit_open' => app(\App\Services\App\CashierCreditService::class)->open($store),
            // A partner's cashier also sells its families' products.
            'partner' => $this->isPartner($store),
            'loyalty' => app(\App\Services\App\CashierGrowthService::class)->ready() ? app(\App\Services\App\CashierGrowthService::class)->program($store) : null,
            'trial_started' => $trialStarted ? ['days' => $this->cashier->settings()['trial_days'], 'ends_at' => $trialStarted->ends_at->toISOString()] : null,
        ]]);
    }

    /** The store's VAT details, the same record as in the store details page. */
    public function tax(Request $request): JsonResponse
    {
        return response()->json(['data' => app(\App\Services\App\StoreTaxService::class)->payload($this->store($request))]);
    }

    public function saveTax(Request $request): JsonResponse
    {
        abort_unless($this->ctx($request)->isOwner(), 403, 'هذه لصاحب المتجر فقط.');
        $tax = app(\App\Services\App\StoreTaxService::class);
        $data = $request->validate($tax->rules(), ['vat_number.regex' => 'الرقم الضريبي ١٥ رقم، يبدأ بـ 3 وينتهي بـ 3.']);
        $store = $this->store($request);
        $tax->save($store, $data['trade_name'] ?? null, $data['vat_number'] ?? null);

        return response()->json(['message' => 'تم حفظ البيانات الضريبية.', 'data' => $tax->payload($store->refresh())]);
    }

    /** «صفة المسؤول»: the owner is called المالك or المالكة wherever the title shows. */
    public function ownerTitle(Request $request): JsonResponse
    {
        $store = $this->store($request);
        abort_unless($this->ctx($request)->isOwner(), 403, 'هذه لصاحب المتجر فقط.');
        if ($request->isMethod('put')) {
            $data = $request->validate(['value' => ['required', 'in:'.implode(',', array_keys(\App\Support\OwnerTitle::LABELS))]]);
            $store->forceFill(['owner_title' => $data['value']])->save();
        }

        return response()->json(['message' => 'تم الحفظ.', 'data' => \App\Support\OwnerTitle::payload($store)]);
    }

    /** One launch offer per family, when the owner switched it on for its plan. */
    public function claimLaunchOffer(Request $request): JsonResponse
    {
        $store = $this->store($request);
        abort_unless($this->ctx($request)->isOwner(), 403, 'هذه لصاحب المتجر فقط.');
        $result = DB::transaction(function () use ($store): array {
            $family = \App\Models\ProductiveFamily::query()->whereKey($store->productive_family_id)->lockForUpdate()->firstOrFail();
            $plan = app(\App\Services\App\FamilyStorefrontService::class)->catalogEntitlement($family)['plan'] ?? 'free';
            $offer = $this->cashier->launchOfferFor($family, $plan);
            abort_unless($offer !== null, 422, 'العرض غير متاح لحسابك.');
            $grant = $this->cashier->addTime($family->id, $offer['days'] * 86400, 'launch_offer', 'عرض الإطلاق');

            return ['ends_at' => $grant->ends_at->toISOString(), 'days' => $offer['days']];
        });

        return response()->json(['message' => 'تم تفعيل كاشير زاد برو.', 'data' => $result]);
    }

    public function sell(Request $request): JsonResponse
    {
        $store = $this->store($request);
        $this->requireFeature($store, 'quick_sale');
        $ctx = $this->ctx($request);
        abort_unless($ctx->can('sell'), 403, 'ما عندك صلاحية البيع.');
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:60'],
            'items.*.product_id' => ['nullable', 'integer'],
            'items.*.name' => ['required_without:items.*.product_id', 'nullable', 'string', 'max:120'],
            'items.*.unit_price' => ['required_without:items.*.product_id', 'nullable', 'numeric', 'min:0', 'max:100000'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:10000'],
            'items.*.option_id' => ['nullable', 'integer'],
            'items.*.discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            // «السعر بعد الخصم»: the exact price of one piece; it wins over the percent.
            'items.*.final_price' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'payment_method' => ['required', 'in:cash,network,transfer,apple_pay,other,credit'],
            // «آجل»: whose account, and when he pays (optional).
            'credit_customer_id' => ['required_if:payment_method,credit', 'nullable', 'integer'],
            'credit_due_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.now(self::TZ)->toDateString()],
            'channel' => ['required', 'in:door,shop,bazaar'],
            'customer_phone' => ['nullable', 'string', 'regex:/^\+?[0-9\s-]{9,15}$/'],
            'discount' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'vat' => ['sometimes', 'boolean'],
            'customer_name' => ['nullable', 'string', 'max:120'],
            'customer_vat_number' => ['nullable', 'string', 'regex:'.\App\Services\App\StoreTaxService::NUMBER_REGEX],
            'customer_street' => ['nullable', 'string', 'max:100'],
            'customer_building' => ['nullable', 'digits:4'],
            'customer_district' => ['nullable', 'string', 'max:80'],
            'customer_city' => ['nullable', 'string', 'max:60'],
            'customer_postal' => ['nullable', 'digits:5'],
            'loyalty_redeem' => ['sometimes', 'boolean'],
            'loyalty_card' => ['nullable', 'string', 'max:120'],
            // «وضع المعارض»: the sale belongs to the open fair.
            'bazaar_id' => ['nullable', 'integer'],
            // «توصيل من عندي»: the shop delivers it itself; the price is its own and goes on the same invoice.
            'delivery' => ['nullable', 'array'],
            // «zad»: a Zad Sync courier, paid from the shop's wallet; delivery.fee is then what the customer pays the shop.
            'delivery.mode' => ['required_with:delivery', 'in:own,zad'],
            'delivery.size' => ['nullable', 'in:small,medium,large'],
            'delivery.expected_price' => ['required_if:delivery.mode,zad', 'nullable', 'numeric', 'min:0'],
            'delivery.ready_in' => ['nullable', 'integer', 'min:0', 'max:180'],
            'delivery.fee' => ['nullable', 'numeric', 'min:0', 'max:5000', 'decimal:0,2'],
            'delivery.latitude' => ['nullable', 'numeric', 'between:16,32.5', 'required_with:delivery.longitude'],
            'delivery.longitude' => ['nullable', 'numeric', 'between:34,56', 'required_with:delivery.latitude'],
            'delivery.note' => ['nullable', 'string', 'max:200'],
            // «ملاحظة»: for the shop; on the invoice only when the cashier says so.
            'note' => ['nullable', 'string', 'max:300'],
            'note_public' => ['sometimes', 'boolean'],
            'order_pager' => ['sometimes', 'boolean'],
            'order_eta_minutes' => ['nullable', 'integer', 'min:1', 'max:180'],
            // «شاشتك في جوالك»: the counter sticker whose customer's phone gets this sale.
            'mirror_station_id' => ['nullable', 'integer', 'min:1'],
        ], [
            'credit_customer_id.required_if' => 'اختر العميل اللي بيشتري آجل.',
            'credit_due_on.after_or_equal' => 'موعد السداد لازم يكون اليوم أو بعده.',
            'customer_vat_number.regex' => 'رقم العميل الضريبي ١٥ رقم، يبدأ بـ 3 وينتهي بـ 3.',
            'customer_building.digits' => 'رقم مبنى العميل ٤ أرقام.',
            'customer_postal.digits' => 'الرمز البريدي للعميل ٥ أرقام.',
        ]);
        if (! empty($data['customer_vat_number']) && app(\App\Services\App\ZatcaService::class)->activeUnit($store)) {
            // A B2B (standard) e-invoice needs the buyer's national address.
            foreach (['customer_name' => 'اسم المؤسسة', 'customer_street' => 'الشارع', 'customer_building' => 'رقم المبنى',
                'customer_district' => 'الحي', 'customer_city' => 'المدينة', 'customer_postal' => 'الرمز البريدي'] as $k => $label) {
                abort_if(blank($data[$k] ?? null), 422, 'للفاتورة الضريبية لمنشأة: اكتب '.$label.' للعميل.');
            }
        }
        $bazaar = null;
        if (! empty($data['bazaar_id'])) {
            $bazaar = app(\App\Services\App\CashierBazaarService::class)->current($store);
            abort_unless($bazaar?->id === (int) $data['bazaar_id'], 422, 'المعرض انقفل. ارجع وبِع من المحل.');
            $data['channel'] = 'bazaar';
        }
        $creditCustomer = null;
        if ($data['payment_method'] === \App\Services\App\CashierCreditService::METHOD) {
            $credit = app(\App\Services\App\CashierCreditService::class);
            abort_unless($credit->open($store), 403, 'البيع بالآجل ما انفتح لمحلك لسه.');
            abort_unless($ctx->can('credit'), 403, 'ما عندك صلاحية البيع بالآجل.');
            $creditCustomer = \App\Models\CashierCreditCustomer::query()->where('store_id', $store->id)->find($data['credit_customer_id']);
            abort_unless($creditCustomer, 422, 'العميل غير موجود في دفتر الآجل.');
            // The invoice carries his name and phone.
            $data['customer_phone'] = $data['customer_phone'] ?? '0'.substr($creditCustomer->phone, 3);
            $data['customer_name'] = $data['customer_name'] ?? $creditCustomer->name;
        }
        $pager = app(\App\Services\App\CashierPagerService::class);
        if (! empty($data['loyalty_card']) && $pager->ready()) {
            // The customer showed his loyalty card QR: it stands for his phone number.
            $member = $pager->memberByCard($store, $data['loyalty_card']);
            abort_unless($member, 422, 'بطاقة الولاء هذي مو لمتجرك.');
            $data['customer_phone'] = '0'.substr($member->phone, 3);
        }
        $ids = collect($data['items'])->pluck('product_id')->filter()->unique()->values();
        $products = Product::query()->where('store_id', $store->id)->whereIn('id', $ids)->get()->keyBy('id');
        abort_unless($products->count() === $ids->count(), 422, 'منتج غير موجود في متجرك.');
        $customItems = collect($data['items'])->filter(fn ($i) => empty($i['product_id']));
        if ($customItems->isNotEmpty()) {
            abort_unless($this->cashier->entitlement($store->productiveFamily)['tier'] === 'pro', 422,
                'أضف المنتج في متجرك على زاد سينك عشان يطلع لك هنا.');
        }
        $stockLive = app(\App\Services\App\CashierInventoryService::class)->active($store);
        foreach (collect($data['items'])->groupBy('product_id') as $productId => $lines) {
            $product = $productId ? $products->get((int) $productId) : null;
            $wanted = (int) $lines->sum('quantity');
            if ($stockLive && $product && $product->track_stock && $wanted > (int) $product->stock_quantity) {
                abort(422, (int) $product->stock_quantity > 0
                    ? 'باقي '.(int) $product->stock_quantity.' فقط من '.$product->name_ar.'.'
                    : 'نفذت كمية '.$product->name_ar.'.');
            }
        }
        $pricing = \App\Services\App\CashierPricingService::class;
        $settings = app($pricing)->settings($store->id);
        $optionIds = collect($data['items'])->pluck('option_id')->filter()->unique();
        $options = $optionIds->isEmpty() ? collect()
            : \App\Models\CashierProductOption::query()->where('store_id', $store->id)->where('active', true)->whereIn('id', $optionIds)->get()->keyBy('id');
        // A partner's cashier keeps its receipts as they are.
        $showBase = ! $this->isPartner($store);
        $items = collect($data['items'])->map(function (array $i) use ($products, $settings, $options, $pricing, $showBase): array {
            $product = isset($i['product_id']) ? $products->get($i['product_id']) : null;
            $option = empty($i['option_id']) ? null : $options->get($i['option_id']);
            abort_if(! empty($i['option_id']) && (! $option || $option->product_id !== $product?->id), 422, 'هذا الخيار تغيّر، حدّث الصفحة واختره من جديد.');
            $row = $product ? $settings->get($product->id) : null;
            $list = match (true) {
                $option !== null => $option->price,
                $product !== null => $pricing::shopPrice($product, $row),
                default => (float) $i['unit_price'],
            };
            $percent = (float) ($i['discount_percent'] ?? 0);
            $final = isset($i['final_price']) ? round((float) $i['final_price'], 2) : null;
            if ($final !== null) {
                abort_if($final > $list + 0.001, 422, 'السعر بعد الخصم أعلى من السعر الأساسي.');
                $percent = $final < $list ? max(0.01, round((1 - $final / $list) * 100, 2)) : 0.0;
            }

            return [
                'product_id' => $product?->id,
                'name' => ($product ? (string) $product->name_ar : trim((string) $i['name'])).($option ? ' — '.$option->name : ''),
                'quantity' => (int) $i['quantity'],
                'unit_price' => $final ?? ($percent > 0 ? $pricing::discounted($list, $percent) : $list),
                'list_price' => $list,
                'base_price' => $showBase ? max($list, $product && ! $option ? (float) $pricing::basePrice($product, $row) : 0) : 0,
                'discount_percent' => $percent,
                'option_id' => $option?->id,
                'option_name' => $option?->name,
            ];
        })->all();
        $discount = (float) ($data['discount'] ?? 0);
        $linePercent = max(array_column($items, 'discount_percent'));
        // One way or the other: a return could not tell which line a mixed discount belongs to.
        abort_if($discount > 0 && $linePercent > 0, 422, 'اختر خصم الأصناف أو خصم الفاتورة، مو الاثنين.');
        $growth = app(\App\Services\App\CashierGrowthService::class);
        $redeem = null;
        if (! empty($data['loyalty_redeem'])) {
            // The customer's own reward: no discount permission needed, it is added on top.
            $gross = array_sum(array_map(fn ($i) => $i['quantity'] * $i['unit_price'], $items));
            $redeem = $growth->previewRedeem($store, $data['customer_phone'] ?? null, max(0, $gross - $discount));
        }
        if (($discount > 0 || $linePercent > 0) && ! $ctx->isOwner()) {
            abort_unless($ctx->can('discount'), 403, 'ما عندك صلاحية الخصم.');
            $subtotal = array_sum(array_map(fn ($i) => $i['quantity'] * $i['unit_price'], $items));
            $max = (int) ($ctx->staff?->max_discount_percent ?? 0);
            abort_if($linePercent > $max || $discount > $subtotal * $max / 100 + 0.011, 422, "أقصى خصم لك {$max}٪.");
        }
        $delivery = $quote = $courierPhone = $courier = null;
        if (! empty($data['delivery'])) {
            abort_if($this->isPartner($store), 422, 'التوصيل مو متاح في هذا الكاشير.');
            $delivery = ['mode' => $data['delivery']['mode'], 'fee' => round((float) ($data['delivery']['fee'] ?? 0), 2),
                'latitude' => isset($data['delivery']['latitude']) ? (float) $data['delivery']['latitude'] : null,
                'longitude' => isset($data['delivery']['longitude']) ? (float) $data['delivery']['longitude'] : null,
                'note' => $data['delivery']['note'] ?? null];
            if ($delivery['mode'] === 'zad') {
                $couriers = app(\App\Services\App\CashierCourierService::class);
                abort_unless($couriers->open($store), 403, 'مندوب زاد سينك ما انفتح لمحلك لسه.');
                abort_if($delivery['latitude'] === null, 422, 'حدد موقع العميل عشان نحسب سعر المندوب.');
                $courierPhone = \App\Services\App\CashierGrowthService::normalizePhone($data['customer_phone'] ?? null);
                abort_if($courierPhone === null, 422, 'اكتب جوال العميل عشان المندوب يتواصل معه.');
                $quote = $couriers->quote($store, $delivery['latitude'], $delivery['longitude'], $data['delivery']['size'] ?? 'medium');
                // The price agreed to on the screen; if it changed meanwhile, ask again.
                abort_if(abs($quote['price'] - (float) $data['delivery']['expected_price']) > 0.01, 409,
                    'سعر المندوب تغيّر إلى '.\App\Services\App\CashierCreditService::money($quote['price']).' ر.س. افتح التوصيل ووافق عليه من جديد.');
                $delivery['cost'] = $quote['price'];
            }
            if ($delivery['fee'] > 0) {
                // Added after the discounts were checked: a discount is on the goods, never on the ride.
                $items[] = ['product_id' => null, 'name' => 'توصيل', 'quantity' => 1, 'unit_price' => $delivery['fee'], 'delivery' => true];
            }
        }
        $note = $this->isPartner($store) ? '' : trim((string) ($data['note'] ?? ''));
        $shift = $this->staffService->openShift($ctx);
        abort_if($shift === null && ! $ctx->isOwner(), 422, 'افتح الوردية أول.');
        $receipt = $this->receipts->issueQuickSale($store, $items, $data['payment_method'], $data['channel'],
            $data['customer_phone'] ?? null, $discount + ($redeem['amount'] ?? 0), $ctx->staff ? [
                'cashier_staff_id' => $ctx->staff->id,
                'cashier_shift_id' => $shift?->id,
                'staff_name' => $ctx->staff->name,
                'cashier_device_id' => $ctx->device?->id,
            ] : [], [
                'vat' => (bool) ($data['vat'] ?? false),
                'customer_name' => $data['customer_name'] ?? null,
                'customer_vat_number' => $data['customer_vat_number'] ?? null,
                'customer_street' => $data['customer_street'] ?? null,
                'customer_building' => $data['customer_building'] ?? null,
                'customer_district' => $data['customer_district'] ?? null,
                'customer_city' => $data['customer_city'] ?? null,
                'customer_postal' => $data['customer_postal'] ?? null,
            ], $creditCustomer || $bazaar || $delivery || $note !== '' ? function (SaleReceipt $r) use ($note, $store, $creditCustomer, $bazaar, $delivery, $data, $ctx, $shift, $quote, $courierPhone, &$courier): void {
                $note !== '' && $r->forceFill(['note' => $note, 'note_public' => (bool) ($data['note_public'] ?? false)])->save();
                $delivery && $r->forceFill(['delivery' => $delivery])->save();
                if ($quote !== null) {
                    $courier = app(\App\Services\App\CashierCourierService::class)->create($store, $r, ['latitude' => $delivery['latitude'], 'longitude' => $delivery['longitude'],
                        'size' => $data['delivery']['size'] ?? 'medium', 'note' => $delivery['note'], 'ready_in' => (int) ($data['delivery']['ready_in'] ?? 0),
                        'customer_fee' => $delivery['fee'], 'phone' => '0'.substr($courierPhone, 3), 'name' => $data['customer_name'] ?? null], $quote, request()->user()?->id);
                }
                $bazaar && $r->forceFill(['bazaar_id' => $bazaar->id])->save();
                $creditCustomer && app(\App\Services\App\CashierCreditService::class)->recordSale($creditCustomer, $r, $data['credit_due_on'] ?? null, [
                    'staff_id' => $ctx->staff?->id, 'staff_name' => $ctx->staff?->name, 'shift_id' => $shift?->id, 'note' => $note !== '' ? $note : null,
                ]);
            } : null);
        if ($courier !== null && (int) ($data['delivery']['ready_in'] ?? 0) === 0) {
            try {
                app(\App\Services\App\CashierCourierService::class)->release($courier, $request->user()?->id);
            } catch (\Throwable $e) {
                report($e); // the minute command offers it
            }
        }
        try {
            app(\App\Services\App\CashierCustomerBook::class)->remember($store, ['name' => $data['customer_name'] ?? null, 'phone' => $data['customer_phone'] ?? null,
                'vat_number' => $data['customer_vat_number'] ?? null, 'street' => $data['customer_street'] ?? null, 'building' => $data['customer_building'] ?? null,
                'district' => $data['customer_district'] ?? null, 'city' => $data['customer_city'] ?? null, 'postal' => $data['customer_postal'] ?? null,
                'latitude' => $delivery['latitude'] ?? null, 'longitude' => $delivery['longitude'] ?? null, 'place_note' => $delivery['note'] ?? null]);
        } catch (\Throwable $e) {
            report($e); // the sale stands without it
        }
        $loyalty = $growth->ready() ? $growth->applySale($store, $receipt, $redeem) : null;
        $order = null;
        if ($pager->ready()) {
            if ($loyalty && isset($loyalty['id'])) {
                $loyalty['card_url'] = $pager->cardUrl($pager->cardToken((int) $loyalty['id']));
            }
            if (! empty($data['order_pager']) && ($this->cashier->entitlement($store->productiveFamily)['tier'] ?? null) === 'pro') {
                $order = $pager->orderPayload($pager->startOrder($store, $receipt, (int) ($data['order_eta_minutes'] ?? 10)));
            }
        }
        $payload = $this->receipts->payload($receipt);
        $mirror = app(\App\Services\App\CashierMirrorService::class);
        $mirrored = false;
        if (! empty($data['mirror_station_id']) && $mirror->ready()) {
            $mirror->finish($store, (int) $data['mirror_station_id'], $receipt, $payload, $loyalty, $order);
            $mirrored = true;
        }

        return response()->json(['message' => 'تم حفظ البيع وإصدار الإيصال.', 'data' => $payload + [
            'mirrored' => $mirrored,
            'loyalty' => $loyalty,
            'order' => $order,
            'courier' => $courier ? app(\App\Services\App\CashierCourierService::class)->payload($courier->fresh('order.driver')) : null,
            'whatsapp' => $growth->whatsappMessage($store, $receipt, $payload['url'], $loyalty, $order['order_url'] ?? null,
                $courier ? \App\Services\App\CashierCourierService::trackUrl($courier) : null),
        ]], 201);
    }

    /** The store's products for the cashier, for whoever is using it (owner or employee). */
    public function products(Request $request): JsonResponse
    {
        $store = $this->store($request);
        $this->requireFeature($store, 'quick_sale');
        $products = Product::query()->where('store_id', $store->id)->whereNull('deleted_at')
            ->where('status', '!=', 'archived')
            // A partner's families' products sell at the cashier through «منتجات الأسر» (agency invoice), never here.
            ->when(\Illuminate\Support\Facades\Schema::hasColumn('products', 'partner_family_product_id'), fn ($q) => $q->whereNull('partner_family_product_id'))
            ->latest()->get();
        $pricing = app(\App\Services\App\CashierPricingService::class);
        $settings = $pricing->settings($store->id);
        $options = $pricing->options($store->id);

        return response()->json(['data' => $products->map(function (Product $p) use ($settings, $options, $pricing): array {
            $first = is_array($p->images) ? ($p->images[0] ?? null) : null;
            $row = $settings->get($p->id);

            return [
                'id' => $p->id,
                'name_ar' => $p->name_ar,
                // The counter price: what the sale will charge.
                'price' => $pricing::shopPrice($p, $row),
                'base_price' => $pricing::basePrice($p, $row),
                'options' => $options->get($p->id, collect())->map(fn ($o) => ['id' => $o->id, 'name' => $o->name, 'price' => $o->price])->values(),
                'status' => $p->status,
                'is_available' => (bool) $p->is_available,
                'cashier_only' => (bool) ($p->cashier_only ?? false),
                'track_stock' => (bool) ($p->track_stock ?? false),
                'stock_quantity' => $p->track_stock ? (int) $p->stock_quantity : null,
                'images' => is_array($p->images) ? $p->images : [],
                'image_url' => is_string($first) && $first !== ''
                    ? (filter_var($first, FILTER_VALIDATE_URL) !== false ? $first : \Illuminate\Support\Facades\Storage::disk('public')->url(ltrim($first, '/')))
                    : null,
            ];
        })->values()]);
    }

    /** The newest direct sale for the customer-facing screen (QR of the receipt). */
    public function display(Request $request): JsonResponse
    {
        $store = $this->store($request);
        $receipt = SaleReceipt::query()->where('store_id', $store->id)->where('sale_type', SaleReceipt::TYPE_QUICK)
            ->where('issued_at', '>=', now()->subMinutes(3))->latest('id')->first();

        return response()->json(['data' => $receipt ? [
            'id' => $receipt->id,
            'number' => $receipt->number,
            'total' => (float) $receipt->total,
            'items' => $receipt->items ?? [],
            'url' => $this->receipts->publicUrl($receipt),
            'issued_at' => $receipt->issued_at?->toISOString(),
            'store_name' => $receipt->store_name,
        ] : null]);
    }

    public function day(Request $request): JsonResponse
    {
        $store = $this->store($request);
        $this->requireFeature($store, 'day_close');
        abort_unless($this->ctx($request)->can('reports'), 403, 'ما عندك صلاحية التقارير.');
        $date = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']])['date'] ?? null;
        $day = $date ? Carbon::parse($date, self::TZ) : now(self::TZ);

        return response()->json(['data' => $this->dayTotals($store, $day) + ['date' => $day->toDateString()]]);
    }

    public function inventory(Request $request): JsonResponse
    {
        $store = $this->store($request);
        $this->requireFeature($store, 'inventory');

        $ctx = $this->ctx($request);
        abort_unless($ctx->can('inventory') || $ctx->can('sell'), 403, 'ما عندك صلاحية المخزون.');
        $snapshot = app(\App\Services\App\CashierInventoryService::class)->snapshot($store);
        if (! $ctx->can('reports')) {
            $snapshot['products'] = array_map(fn ($p) => array_diff_key($p, array_flip(['unit_cost', 'profit', 'recipe', 'options', 'shop_extra_cost', 'online_extra_cost'])), (array) $snapshot['products']);
            $snapshot['materials'] = array_map(fn ($m) => array_diff_key($m, array_flip(['unit_cost', 'value'])), (array) $snapshot['materials']);
        }

        return response()->json(['data' => $snapshot + [
            'coverage' => $ctx->can('reports') ? app(\App\Services\App\CashierPricingService::class)->coverage($store) : null,
            'features' => $this->cashier->entitlement($store->productiveFamily)['features'],
        ]]);
    }

    /** Stock of one product: track it, set the quantity, or keep it in the cashier only. */
    public function updateStock(Request $request, Product $product): JsonResponse
    {
        $store = $this->store($request);
        // Quantities are Pro; keeping a product in the cashier only is not.
        $this->requireFeature($store, $request->hasAny(['track_stock', 'stock_quantity']) ? 'inventory' : 'quick_sale');
        abort_unless($product->store_id === $store->id, 404);
        $data = $request->validate([
            'track_stock' => ['sometimes', 'boolean'],
            'stock_quantity' => ['sometimes', 'integer', 'min:0', 'max:1000000'],
            'cashier_only' => ['sometimes', 'boolean'],
        ]);
        $inventory = app(\App\Services\App\CashierInventoryService::class);
        DB::transaction(function () use ($data, $product, $store, $inventory): void {
            Product::query()->whereKey($product->id)->lockForUpdate()->first();
            abort_if(array_key_exists('cashier_only', $data) && ! $data['cashier_only'] && \App\Services\App\CashierAccountService::isCashierOnly($store), 422, 'حسابك كاشير فقط، فمنتجاتك ما تنعرض في السوق.');
            if (array_key_exists('cashier_only', $data) && $data['cashier_only'] !== (bool) $product->cashier_only) {
                $this->checkCatalogLimits($store, $data['cashier_only']);
                $product->forceFill(['cashier_only' => $data['cashier_only']])->save();
            }
            if (array_key_exists('track_stock', $data)) {
                $product->forceFill(['track_stock' => $data['track_stock'], 'stock_quantity' => $data['track_stock'] ? (int) ($product->stock_quantity ?? 0) : null])->save();
            }
            if (array_key_exists('stock_quantity', $data)) {
                if (! $product->track_stock) {
                    $product->forceFill(['track_stock' => true, 'stock_quantity' => 0])->save();
                }
                $inventory->moveProduct($product->id, $data['stock_quantity'] - (int) $product->fresh()->stock_quantity, 'adjust', 'manual');
            }
        });

        return response()->json(['message' => 'تم تحديث المخزون.', 'data' => collect($inventory->snapshot($store)['products'])->firstWhere('id', $product->id)]);
    }

    /** A product moving between the online store and the cashier respects both limits. */
    public function checkCatalogLimits(Store $store, bool $toCashierOnly): void
    {
        if ($toCashierOnly) {
            $limit = $this->cashier->settings()['cashier_only_limit'];
            $count = Product::query()->where('store_id', $store->id)->where('cashier_only', true)->count();
            abort_if($count >= $limit, 422, "وصلت لحد منتجات الكاشير ({$limit}).");

            return;
        }
        $platform = (int) app(\App\Services\App\PlatformOperationGate::class)->number('products_categories', 'maximumProductsPerStore', 10);
        $limit = app(\App\Services\App\FamilyStorefrontService::class)->productLimit($store, $platform);
        $count = Product::query()->where('store_id', $store->id)->onlineVisible()->count();
        abort_if($limit > 0 && $count >= $limit, 422, "باقتك تسمح بـ {$limit} منتجات في المتجر أونلاين. رقِّ باقتك لعرض منتجات أكثر.");
    }

    public function saveMaterial(Request $request, ?\App\Models\CashierMaterial $material = null): JsonResponse
    {
        $store = $this->store($request);
        $this->requireFeature($store, 'materials');
        abort_if($material && $material->store_id !== $store->id, 404);
        $data = $request->validate([
            'name' => [$material ? 'sometimes' : 'required', 'string', 'max:80'],
            'kind' => ['sometimes', 'in:raw,packaging'],
            'unit' => [$material ? 'sometimes' : 'required', 'string', 'max:30'],
            'quantity' => ['sometimes', 'numeric', 'min:0', 'max:10000000'],
            'add_quantity' => ['sometimes', 'numeric', 'min:0', 'max:10000000'],
            'unit_cost' => ['sometimes', 'numeric', 'min:0', 'max:1000000'],
            'low_alert' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:10000000'],
            // What one bought unit holds, in the unit recipes use: a 20 kg bag is 20000 جم.
            'pack_size' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'max:100000000'],
            'use_unit' => ['required_with:pack_size', 'nullable', \Illuminate\Validation\Rule::in(\App\Services\App\CashierPricingService::USE_UNITS)],
        ]);
        $inventory = app(\App\Services\App\CashierInventoryService::class);
        $material = DB::transaction(function () use ($data, $material, $store, $inventory): \App\Models\CashierMaterial {
            if (! $material) {
                abort_if(\App\Models\CashierMaterial::query()->where('store_id', $store->id)->count() >= 500, 422, 'وصلت للحد الأقصى للمواد.');
                $material = \App\Models\CashierMaterial::query()->create([
                    'store_id' => $store->id, 'name' => $data['name'], 'unit' => $data['unit'],
                    'kind' => $data['kind'] ?? 'raw', 'unit_cost' => $data['unit_cost'] ?? 0, 'low_alert' => $data['low_alert'] ?? null,
                    'pack_size' => $data['pack_size'] ?? null, 'use_unit' => $data['use_unit'] ?? null,
                ]);
                $inventory->moveMaterial($material, (float) ($data['quantity'] ?? 0), 'purchase', 'new');

                return $material->fresh();
            }
            $material = \App\Models\CashierMaterial::query()->whereKey($material->id)->lockForUpdate()->firstOrFail();
            $material->fill(array_intersect_key($data, array_flip(['name', 'kind', 'unit', 'unit_cost', 'low_alert', 'pack_size', 'use_unit'])))->save();
            if ($material->wasChanged('pack_size')) {
                app(\App\Services\App\CashierPricingService::class)->repack($material);
            }
            if (isset($data['add_quantity'])) {
                $inventory->moveMaterial($material, (float) $data['add_quantity'], 'purchase', 'restock');
            } elseif (isset($data['quantity'])) {
                $inventory->moveMaterial($material, (float) $data['quantity'] - $material->quantity, 'adjust', 'manual');
            }

            return $material->fresh();
        });

        return response()->json(['message' => 'تم حفظ المادة.', 'data' => $material], $request->isMethod('post') ? 201 : 200);
    }

    /** A material's price changes, newest first. Owner only. */
    public function materialPrices(Request $request, \App\Models\CashierMaterial $material): JsonResponse
    {
        $store = $this->store($request);
        $this->requireFeature($store, 'materials');
        abort_unless($material->store_id === $store->id, 404);
        abort_unless($this->ctx($request)->isOwner(), 403, 'سجل الأسعار لمالك المحل فقط.');
        $rows = \Illuminate\Support\Facades\Schema::hasTable('cashier_material_prices')
            ? DB::table('cashier_material_prices')->where('material_id', $material->id)->orderByDesc('id')->limit(100)->get()
            : collect();

        return response()->json(['data' => $rows->map(fn ($r) => [
            'unit_cost' => (float) $r->unit_cost,
            'previous_cost' => $r->previous_cost === null ? null : (float) $r->previous_cost,
            'at' => \Illuminate\Support\Carbon::parse($r->created_at, 'UTC')->toIso8601String(),
        ])->values()]);
    }

    public function deleteMaterial(Request $request, \App\Models\CashierMaterial $material): JsonResponse
    {
        $store = $this->store($request);
        $this->requireFeature($store, 'materials');
        abort_unless($material->store_id === $store->id, 404);
        \App\Models\CashierRecipeItem::query()->where('material_id', $material->id)->delete();
        \App\Models\CashierOptionRecipeItem::query()->where('material_id', $material->id)->delete();
        $material->delete();

        return response()->json(['message' => 'تم حذف المادة.']);
    }

    /** Recipe: per material, either how much one product uses, or how many products one unit makes. */
    public function saveRecipe(Request $request, Product $product): JsonResponse
    {
        $store = $this->store($request);
        $this->requireFeature($store, 'recipes');
        abort_unless($product->store_id === $store->id, 404);
        $data = $request->validate([
            'items' => ['present', 'array', 'max:30'],
            'items.*.material_id' => ['required', 'integer'],
            'items.*.per_unit' => ['nullable', 'numeric', 'gt:0', 'max:100000'],
            'items.*.yield' => ['nullable', 'numeric', 'gt:0', 'max:1000000'],
        ]);
        $ids = collect($data['items'])->pluck('material_id')->unique();
        abort_unless(\App\Models\CashierMaterial::query()->where('store_id', $store->id)->whereIn('id', $ids)->count() === $ids->count(), 422, 'مادة غير موجودة.');
        DB::transaction(function () use ($data, $product): void {
            \App\Models\CashierRecipeItem::query()->where('product_id', $product->id)->delete();
            foreach ($data['items'] as $item) {
                $perUnit = isset($item['per_unit']) ? (float) $item['per_unit'] : (isset($item['yield']) ? 1 / (float) $item['yield'] : null);
                abort_if($perUnit === null, 422, 'حدد الكمية لكل مادة.');
                \App\Models\CashierRecipeItem::query()->updateOrCreate(
                    ['product_id' => $product->id, 'material_id' => $item['material_id']],
                    ['per_unit' => round($perUnit, 10)],
                );
            }
        });
        $snapshot = app(\App\Services\App\CashierInventoryService::class)->snapshot($store);

        return response()->json(['message' => 'تم حفظ الوصفة.', 'data' => collect($snapshot['products'])->firstWhere('id', $product->id)]);
    }

    private function isPartner(Store $store): bool
    {
        return \Illuminate\Support\Facades\Schema::hasTable('partner_accounts')
            && \App\Models\PartnerAccount::query()->where('productive_family_id', $store->productive_family_id)->exists();
    }

    /** The product sheet: counter price, options, recipe in grams / ml / pieces, extra costs. Owner only. */
    public function savePricing(Request $request, Product $product): JsonResponse
    {
        $store = $this->store($request);
        $this->requireFeature($store, 'recipes');
        abort_unless($this->ctx($request)->isOwner(), 403, 'تعديل الأسعار والتكلفة لمالك المحل فقط.');
        abort_unless($product->store_id === $store->id, 404);
        $line = ['material_id' => ['required', 'integer'], 'amount' => ['required', 'numeric', 'gt:0', 'max:10000000']];
        $data = $request->validate([
            'shop_price' => ['present', 'nullable', 'numeric', 'min:0', 'max:100000'],
            'shop_extra_cost' => ['sometimes', 'numeric', 'min:0', 'max:100000'],
            'online_extra_cost' => ['sometimes', 'numeric', 'min:0', 'max:100000'],
            'made_to_order' => ['sometimes', 'boolean'],
            'recipe' => ['present', 'array', 'max:30'],
            'recipe.*.material_id' => $line['material_id'],
            'recipe.*.amount' => $line['amount'],
            'options' => ['present', 'array', 'max:20'],
            'options.*.id' => ['nullable', 'integer'],
            'options.*.name' => ['required', 'string', 'max:60', 'distinct'],
            'options.*.price' => ['required', 'numeric', 'min:0', 'max:100000'],
            'options.*.recipe' => ['present', 'array', 'max:30'],
            'options.*.recipe.*.material_id' => $line['material_id'],
            'options.*.recipe.*.amount' => $line['amount'],
        ], ['options.*.name.required' => 'اكتب اسم كل خيار.', 'options.*.name.distinct' => 'فيه خيارين بنفس الاسم.', 'options.*.price.required' => 'اكتب سعر كل خيار.']);
        app(\App\Services\App\CashierPricingService::class)->save($store, $product, $data);
        $snapshot = app(\App\Services\App\CashierInventoryService::class)->snapshot($store);

        return response()->json(['message' => 'تم حفظ المنتج.', 'data' => collect($snapshot['products'])->firstWhere('id', $product->id)]);
    }

    public function produce(Request $request): JsonResponse
    {
        $store = $this->store($request);
        $this->requireFeature($store, 'recipes');
        $data = $request->validate([
            'product_id' => ['required', 'integer'],
            // What actually came out; «planned_quantity» is what should have (older apps send only the first).
            'quantity' => ['required', 'integer', 'min:0', 'max:100000'],
            'planned_quantity' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'option_id' => ['nullable', 'integer'],
        ]);
        abort_if($data['quantity'] === 0 && empty($data['planned_quantity']), 422, 'اكتب كم طلع.');
        $product = Product::query()->where('store_id', $store->id)->findOrFail($data['product_id']);
        abort_if(! empty($data['option_id']) && ! \App\Models\CashierProductOption::query()->where('product_id', $product->id)->where('active', true)->whereKey($data['option_id'])->exists(), 422, 'الخيار غير موجود.');
        $ctx = $this->ctx($request);
        $production = app(\App\Services\App\CashierInventoryService::class)->produce($store, $product, $data['quantity'], $request->user()?->id,
            $data['planned_quantity'] ?? null, $ctx->isOwner() ? null : $ctx->staff, $data['option_id'] ?? null);
        $short = collect($production->materials)->where('short', true)->pluck('name');
        app(\App\Services\App\CashierSupplyService::class)->afterMaterialsUsed($store);

        return response()->json([
            'message' => $short->isEmpty() ? 'تم تسجيل الإنتاج.' : 'تم تسجيل الإنتاج، وبعض المواد ما كانت كافية: '.$short->implode('، '),
            'data' => $production,
        ], 201);
    }

    /** «الهدر»: names and amounts are for the owner only. */
    public function waste(Request $request): JsonResponse
    {
        $store = $this->wasteStore($request);
        $month = $request->validate(['month' => ['nullable', 'date_format:Y-m']])['month'] ?? now(self::TZ)->format('Y-m');

        return response()->json(['data' => app(\App\Services\App\CashierWasteService::class)->report($store, $month)]);
    }

    public function saveWasteTolerance(Request $request): JsonResponse
    {
        $store = $this->wasteStore($request);
        $data = $request->validate(['tolerance_percent' => ['required', 'numeric', 'min:0', 'max:50']]);
        app(\App\Services\App\CashierWasteService::class)->setTolerance($store, (float) $data['tolerance_percent']);

        return response()->json(['message' => 'تم الحفظ.', 'data' => $data]);
    }

    private function wasteStore(Request $request): Store
    {
        $store = $this->store($request);
        $this->requireFeature($store, 'recipes');
        abort_unless($this->ctx($request)->isOwner(), 403, 'تقرير الهدر للمالك فقط.');
        abort_unless(app(\App\Services\App\CashierWasteService::class)->ready(), 503, 'تقرير الهدر يتفعّل بعد تحديث الخادم.');

        return $store;
    }

    /** Inventory report: products, materials and the last productions, as xlsx, pdf or doc. */
    public function exportInventory(Request $request): \Illuminate\Http\Response
    {
        $store = $this->store($request);
        $this->requireFeature($store, 'reports');
        $format = (string) $request->validate(['format' => ['required', 'in:xlsx,pdf,doc']])['format'];
        $snap = app(\App\Services\App\CashierInventoryService::class)->snapshot($store);
        $productRows = array_map(fn ($p) => [$p['name'], $p['cashier_only'] ? 'كاشير فقط' : 'المتجر والكاشير',
            $p['stock'] ?? '—', $p['price'], $p['unit_cost'] ?? '—', $p['profit'] ?? '—'], $snap['products']);
        $materialRows = array_map(fn ($m) => [$m['name'], $m['kind'] === 'packaging' ? 'تغليف' : 'مادة خام',
            $m['quantity'].' '.$m['unit'], $m['unit_cost'], $m['value'], $m['low'] ? 'قرب يخلص' : ''], $snap['materials']);
        $sections = [
            ['المنتجات', ['المنتج', 'العرض', 'الكمية', 'السعر', 'التكلفة', 'الربح'], $productRows],
            ['المواد الخام والتغليف', ['المادة', 'النوع', 'الكمية', 'سعر الوحدة', 'القيمة', 'تنبيه'], $materialRows],
        ];
        $name = 'inventory-'.now(self::TZ)->format('Y-m-d');

        if ($format === 'xlsx') {
            $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
            foreach ($sections as $i => [$title, $headers, $rows]) {
                $sheet = $i === 0 ? $book->getActiveSheet() : $book->createSheet();
                $sheet->setTitle($title === 'المنتجات' ? 'المنتجات' : 'المواد')->setRightToLeft(true);
                $sheet->fromArray($headers, null, 'A1');
                $sheet->fromArray($rows, null, 'A2');
                $sheet->getStyle('A1:F1')->getFont()->setBold(true);
                foreach (range('A', 'F') as $col) {
                    $sheet->getColumnDimension($col)->setAutoSize(true);
                }
            }
            ob_start();
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save('php://output');

            return response((string) ob_get_clean(), 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="'.$name.'.xlsx"',
            ]);
        }
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $html = '<html lang="ar" dir="rtl"><head><meta charset="utf-8"><style>body{font-family:'.($format === 'doc' ? 'Arial' : 'sans-serif')
            .';color:#102B4E;font-size:10pt}h1{color:#FF7900;font-size:16pt}h2{font-size:13pt;margin-top:16px}table{width:100%;border-collapse:collapse}'
            .'th{background:#102B4E;color:#fff;padding:6px}td{border-bottom:1px solid #E6E9EE;padding:5px}</style></head><body dir="rtl">'
            .'<h1>تقرير المخزون — '.$e($store->name_ar).'</h1><p>'.$e(now(self::TZ)->format('Y/m/d h:i A')).' — كاشير زاد</p>';
        foreach ($sections as [$title, $headers, $rows]) {
            $html .= '<h2>'.$e($title).'</h2><table><tr>'.implode('', array_map(fn ($h) => '<th>'.$e($h).'</th>', $headers)).'</tr>'
                .implode('', array_map(fn ($r) => '<tr>'.implode('', array_map(fn ($c) => '<td>'.$e($c).'</td>', $r)).'</tr>', $rows)).'</table>';
        }
        $html .= '</body></html>';
        if ($format === 'doc') {
            return response($html, 200, ['Content-Type' => 'application/msword; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.$name.'.doc"']);
        }
        $temp = storage_path('app/private/sale-receipt-mpdf');
        \Illuminate\Support\Facades\File::ensureDirectoryExists($temp);
        $pdf = new \Mpdf\Mpdf(['mode' => 'utf-8', 'format' => 'A4', 'tempDir' => $temp, 'autoScriptToLang' => true, 'autoLangToFont' => true]);
        $pdf->SetDirectionality('rtl');
        $pdf->WriteHTML($html);

        return response($pdf->Output('', 'S'), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$name.'.pdf"']);
    }

    private function dayTotals(Store $store, Carbon $day): array
    {
        $receipts = SaleReceipt::query()->where('store_id', $store->id)->where('status', 'paid')
            ->whereBetween('issued_at', [$day->copy()->startOfDay()->utc(), $day->copy()->endOfDay()->utc()])
            ->get(['sale_type', 'payment_method', 'total']);
        $direct = $receipts->where('sale_type', '!=', SaleReceipt::TYPE_PLATFORM);
        $methods = [];
        foreach ($direct->groupBy('payment_method') as $method => $group) {
            $methods[] = [
                'method' => $method,
                'label' => SaleReceiptService::METHOD_LABELS[$method] ?? $method,
                'count' => $group->count(),
                'total' => round((float) $group->sum('total'), 2),
            ];
        }

        // Returns made that day come off the day's direct sales, by how the money went back.
        $returns = \Illuminate\Support\Facades\Schema::hasTable('sale_returns')
            ? \App\Models\SaleReturn::query()->where('store_id', $store->id)
                ->whereBetween('issued_at', [$day->copy()->startOfDay()->utc(), $day->copy()->endOfDay()->utc()])
                ->get(['refund_method', 'total'])
            : collect();
        foreach ($methods as &$m) {
            $m['total'] = round($m['total'] - (float) $returns->where('refund_method', $m['method'])->sum('total'), 2);
        }
        unset($m);
        $returnsTotal = round((float) $returns->sum('total'), 2);

        return [
            'direct_total' => round((float) $direct->sum('total') - $returnsTotal, 2),
            'returns_total' => $returnsTotal,
            'returns_count' => $returns->count(),
            'direct_count' => $direct->count(),
            'online_total' => round((float) $receipts->where('sale_type', SaleReceipt::TYPE_PLATFORM)->sum('total'), 2),
            'online_count' => $receipts->where('sale_type', SaleReceipt::TYPE_PLATFORM)->count(),
            'methods' => $methods,
            // Old debts paid back today. They are not sales, so they stand apart.
            'credit_collected' => app(\App\Services\App\CashierCreditService::class)->collected($store, $day->copy()->startOfDay()->utc(), $day->copy()->endOfDay()->utc()),
            // Deposits and payments for orders for later: their sale counts on the day of delivery.
            'bulk_collected' => app(\App\Services\App\CashierBulkService::class)->collected($store, $day->copy()->startOfDay()->utc(), $day->copy()->endOfDay()->utc()),
        ];
    }

    private function ctx(Request $request): \App\Services\App\CashierContext
    {
        return $this->staffService->resolve($request);
    }

    private function requireFeature(Store $store, string $feature): void
    {
        $request = request();
        if (in_array($request->route()?->getActionMethod(), ['updateStock', 'saveRecipe', 'saveMaterial', 'deleteMaterial', 'produce', 'exportInventory'], true)) {
            abort_unless($this->ctx($request)->can('inventory'), 403, 'ما عندك صلاحية المخزون.');
        }
        $features = $this->cashier->entitlement($store->productiveFamily)['features'];
        abort_unless(! empty($features[$feature]), 403, 'هذه الميزة تتطلب كاشير زاد (الباقة الذهبية أو كاشير برو).');
    }

    private function store(Request $request): Store
    {
        return $this->ctx($request)->store;
    }
}
