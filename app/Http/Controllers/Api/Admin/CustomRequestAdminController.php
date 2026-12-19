<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\CustomMessage;
use App\Models\CustomOffer;
use App\Models\CustomRequest;
use App\Models\CustomRequestStore;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Store;
use App\Services\App\CustomRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * «على كيفك» in the dashboard: every request with its full timeline, the service settings,
 * and the interventions (invite / remove / replace a family, close a request).
 * Every intervention needs a reason and is written into the request's own chat and order history.
 */
class CustomRequestAdminController extends Controller
{
    public function __construct(private readonly CustomRequestService $service)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $status = (string) $request->query('status', '');
        $search = trim((string) $request->query('q', ''));
        $query = CustomRequest::query()->with(['order', 'targetStore'])->withCount(['offers', 'participants'])->latest('id');
        if ($status !== '') {
            $query->where('status', $status);
        }
        if ($search !== '') {
            $query->where(fn ($q) => $q->where('number', 'like', "%{$search}%")->orWhere('description', 'like', "%{$search}%")->orWhere('contact_phone', 'like', "%{$search}%"));
        }
        $page = $query->paginate(min(100, max(10, (int) $request->query('per_page', 30))));

        $counts = CustomRequest::query()->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status');
        $today = CustomRequest::query()->where('status', 'paid')->where('updated_at', '>=', now()->startOfDay())->count();
        $waitingOffer = CustomRequest::query()->where('status', 'open')
            ->whereDoesntHave('offers')->count();

        return response()->json([
            'data' => collect($page->items())->map(fn (CustomRequest $r) => $this->row($r))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'stats' => [
                'open' => (int) ($counts['open'] ?? 0),
                'waiting_offer' => $waitingOffer,
                'agreed' => (int) ($counts['agreed'] ?? 0),
                'paid' => (int) ($counts['paid'] ?? 0),
                'paid_today' => $today,
                'expired' => (int) ($counts['expired'] ?? 0),
                'cancelled' => (int) ($counts['cancelled'] ?? 0) + (int) ($counts['closed'] ?? 0),
            ],
        ]);
    }

    public function show(CustomRequest $customRequest): JsonResponse
    {
        $this->service->refreshState($customRequest);
        $customRequest->load(['order.driver', 'participants.store', 'targetStore']);
        $offers = CustomOffer::query()->where('custom_request_id', $customRequest->id)->orderBy('id')->get();
        $messages = CustomMessage::query()->where('custom_request_id', $customRequest->id)->orderBy('id')->get();

        return response()->json(['data' => $this->row($customRequest) + [
            'voice_url' => $customRequest->voice_url,
            'voice_seconds' => $customRequest->voice_seconds,
            'image_url' => $customRequest->image_url,
            'address' => $customRequest->address,
            'latitude' => $customRequest->latitude,
            'longitude' => $customRequest->longitude,
            'closed_reason' => $customRequest->closed_reason,
            'participants' => $customRequest->participants->map(fn (CustomRequestStore $p): array => [
                'store_id' => $p->store_id,
                'store_name' => $p->store?->name_ar,
                'status' => $p->status,
                'decline_reason' => $p->decline_reason,
                'removed_reason' => $p->removed_reason,
                'distance_km' => $p->distance_km,
                'added_by' => $p->added_by,
            ])->values(),
            'offers' => $offers->map(fn (CustomOffer $o): array => [
                'id' => $o->id, 'store_id' => $o->store_id, 'price' => (float) $o->price, 'note' => $o->note,
                'status' => $o->status, 'created_at' => $o->created_at?->toIso8601String(), 'accepted_at' => $o->accepted_at?->toIso8601String(),
            ])->values(),
            'messages' => $messages->map(fn (CustomMessage $m): array => [
                'id' => $m->id, 'store_id' => $m->store_id, 'sender_role' => $m->sender_role, 'kind' => $m->kind,
                'body' => $m->body, 'amount' => $m->amount !== null ? (float) $m->amount : null,
                'voice_url' => $m->voice_url, 'voice_seconds' => $m->voice_seconds, 'created_at' => $m->created_at?->toIso8601String(),
            ])->values(),
            'driver' => $customRequest->order?->driver ? ['id' => $customRequest->order->driver->id, 'name' => $customRequest->order->driver->name] : null,
            'external_driver' => $customRequest->external_driver,
            'price_adjustments' => array_values((array) ($customRequest->price_adjustments ?? [])),
        ]]);
    }

    /** Store search for «إضافة أسرة»: nearest active stores that take custom requests. */
    public function candidates(CustomRequest $customRequest): JsonResponse
    {
        $taken = CustomRequestStore::query()->where('custom_request_id', $customRequest->id)->pluck('store_id')->all();
        $stores = Store::query()->whereNull('deleted_at')->where('status', 'active')->whereNotNull('pickup_latitude')
            ->whereNotIn('id', $taken)->get(['id', 'name_ar', 'pickup_latitude', 'pickup_longitude', 'custom_orders', 'rating'])
            ->map(function (Store $s) use ($customRequest): array {
                $km = $this->km((float) $s->pickup_latitude, (float) $s->pickup_longitude, (float) $customRequest->latitude, (float) $customRequest->longitude);

                return ['id' => $s->id, 'name' => $s->name_ar, 'distance_km' => $km, 'rating' => (float) $s->rating,
                    'accepts' => (bool) $this->service->storeSettings($s)['enabled']];
            })->sortBy('distance_km')->take(30)->values();

        return response()->json(['data' => $stores]);
    }

    public function addStore(Request $request, CustomRequest $customRequest): JsonResponse
    {
        $data = $request->validate([
            'store_id' => ['required', 'integer', 'exists:stores,id'],
            'reason' => ['required', 'string', 'max:300'],
        ], ['reason.required' => 'اكتب سبب الإضافة.']);
        $this->service->refreshState($customRequest);
        if (! in_array($customRequest->status, ['open'], true)) {
            throw ValidationException::withMessages(['store_id' => ['الإضافة متاحة والطلب مفتوح. بعد الدفع استخدم «استبدال الأسرة».']]);
        }
        $store = Store::query()->findOrFail($data['store_id']);
        DB::transaction(function () use ($customRequest, $store, $data, $request): void {
            CustomRequestStore::query()->updateOrCreate(
                ['custom_request_id' => $customRequest->id, 'store_id' => $store->id],
                ['status' => 'invited', 'added_by' => 'admin', 'added_by_user_id' => $request->user()?->id, 'removed_reason' => null,
                    'distance_km' => $this->km((float) $store->pickup_latitude, (float) $store->pickup_longitude, (float) $customRequest->latitude, (float) $customRequest->longitude)],
            );
            // The open window restarts so the new family has time to answer.
            $ttl = (int) $this->service->settings()['request_ttl_minutes'];
            if ($customRequest->expires_at === null || $customRequest->expires_at->lt(now()->addMinutes($ttl))) {
                $customRequest->forceFill(['expires_at' => now()->addMinutes($ttl)])->save();
            }
            $this->service->system($customRequest, $store->id, 'أضافت إدارة زاد سينك '.$store->name_ar.' لطلبك. السبب: '.Str::limit($data['reason'], 120), 'admin');
            $this->service->notifyFamily($store, $customRequest, 'طلب «على كيفك» من الإدارة', 'أضافتك الإدارة لطلب: '.Str::limit($customRequest->description, 80));
            $this->service->notifyCustomer($customRequest, 'أسرة جديدة لطلبك', 'أضافت إدارة زاد سينك '.$store->name_ar.' لطلبك «على كيفك».');
        });

        return $this->show($customRequest->fresh());
    }

    public function removeStore(Request $request, CustomRequest $customRequest, int $store): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:300']], ['reason.required' => 'اكتب سبب الإزالة.']);
        $participant = $this->service->participant($customRequest, $store);
        if ($participant->status === 'chosen') {
            throw ValidationException::withMessages(['store' => ['هذي الأسرة اللي اختارها العميل. استخدم «استبدال الأسرة».']]);
        }
        DB::transaction(function () use ($customRequest, $participant, $data): void {
            $participant->forceFill(['status' => 'removed', 'removed_reason' => Str::limit($data['reason'], 290, '')])->save();
            CustomOffer::query()->where('custom_request_id', $customRequest->id)->where('store_id', $participant->store_id)
                ->where('status', 'active')->update(['status' => 'withdrawn']);
            $this->service->system($customRequest, $participant->store_id, 'أزالت الإدارة هذي الأسرة من الطلب. السبب: '.Str::limit($data['reason'], 120), 'admin');
        });

        return $this->show($customRequest->fresh());
    }

    /**
     * After the deal (agreed or paid, before the courier picks it up): another family takes the
     * order at the SAME agreed price. The new family sees the whole chat; the old one is closed out.
     */
    public function replaceStore(Request $request, CustomRequest $customRequest): JsonResponse
    {
        $data = $request->validate([
            'store_id' => ['required', 'integer', 'exists:stores,id'],
            'reason' => ['required', 'string', 'max:300'],
            // The new family's price, when it differs (empty = same price).
            'new_price' => ['nullable', 'numeric', 'min:1', 'max:100000'],
        ], ['reason.required' => 'اكتب سبب الاستبدال.']);
        $this->service->refreshState($customRequest);
        $order = $customRequest->order;
        if ($order === null || ! in_array($customRequest->status, ['agreed', 'paid'], true)) {
            throw ValidationException::withMessages(['store_id' => ['الاستبدال بعد الاتفاق على عرض. قبلها استخدم «إضافة أسرة».']]);
        }
        if (in_array($order->status, [Order::STATUS_PICKED_UP, Order::STATUS_DELIVERING, Order::STATUS_DELIVERED, Order::STATUS_COMPLETED, Order::STATUS_CANCELLED, Order::STATUS_REJECTED], true)) {
            throw ValidationException::withMessages(['store_id' => ['ما يمكن تغيير الأسرة بعد ما استلم المندوب الطلب أو انتهى.']]);
        }
        $new = Store::query()->findOrFail($data['store_id']);
        if ((int) $new->id === (int) $order->store_id) {
            throw ValidationException::withMessages(['store_id' => ['هذي نفس الأسرة الحالية.']]);
        }
        if ($new->pickup_latitude === null || $new->pickup_longitude === null) {
            throw ValidationException::withMessages(['store_id' => ['الأسرة الجديدة ما حددت موقع الاستلام.']]);
        }
        $oldStoreId = (int) $order->store_id;
        $oldName = Store::query()->whereKey($oldStoreId)->value('name_ar');

        DB::transaction(function () use ($customRequest, $order, $new, $oldStoreId, $oldName, $data, $request): void {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            $fromStatus = $order->status;
            $oldPrice = round((float) $order->subtotal, 2);
            $newPrice = isset($data['new_price']) ? round((float) $data['new_price'], 2) : $oldPrice;
            $diff = round($newPrice - $oldPrice, 2);
            $paid = $order->payment_status === Order::PAYMENT_PAID;
            $adjustment = null;
            $priceLine = 'سعرك وموعدك كما هم.';
            if (abs($diff) >= 0.01) {
                if (! $paid) {
                    // Not paid yet: the new price is what the customer pays.
                    $order->forceFill(['subtotal' => $newPrice, 'total' => round($newPrice + (float) $order->delivery_fee - (float) $order->discount, 2)]);
                    \App\Models\OrderItem::query()->where('order_id', $order->id)->whereNull('product_id')->limit(1)->update(['unit_price' => $newPrice, 'total' => $newPrice]);
                    $adjustment = ['type' => 'reprice', 'status' => 'done', 'note' => 'العميل لسه ما دفع: صار يدفع السعر الجديد.'];
                    $priceLine = 'السعر الجديد '.$newPrice.' ر.س بدل '.$oldPrice.' ر.س، وتدفعه قبل التجهيز. ولك تلغي بدون أي رسوم.';
                } elseif ($diff < 0) {
                    // Paid more than the new price: the difference goes back to the customer (done in the payment provider).
                    $adjustment = ['type' => 'refund', 'status' => 'pending', 'note' => 'استرداد الفرق للعميل من لوحة بوابة الدفع، ثم «تم».'];
                    $priceLine = 'سعر الأسرة الجديدة أقل، وبنرجّع لك الفرق '.abs($diff).' ر.س على نفس طريقة الدفع.';
                } else {
                    // Paid, and the new family costs more: Zad Sync covers it, nothing more is asked of the customer.
                    $adjustment = ['type' => 'platform', 'status' => 'pending', 'note' => 'زاد سينك تتحمّل الفرق للأسرة الجديدة في التسوية.'];
                    $priceLine = 'سعرك كما هو، وزاد سينك تتحمّل أي فرق.';
                }
                $adjustment += ['from_price' => $oldPrice, 'to_price' => $newPrice, 'amount' => abs($diff), 'store_id' => $new->id,
                    'at' => now()->toIso8601String(), 'by' => $request->user()?->name];
                $list = (array) ($customRequest->price_adjustments ?? []);
                $list[] = $adjustment;
                $customRequest->forceFill(['price_adjustments' => $list])->save();
            }
            $order->forceFill([
                'store_id' => $new->id,
                'pickup_address' => $new->pickup_address,
                'pickup_latitude' => $new->pickup_latitude,
                'pickup_longitude' => $new->pickup_longitude,
                // The new family starts the preparation again.
                'status' => in_array($fromStatus, [Order::STATUS_PENDING, Order::STATUS_ACCEPTED, Order::STATUS_PREPARING, Order::STATUS_READY], true) ? Order::STATUS_PENDING : $fromStatus,
            ])->save();
            OrderStatusHistory::query()->create([
                'order_id' => $order->id,
                'from_status' => $fromStatus,
                'to_status' => $order->status,
                'note' => 'استبدال الأسرة: '.$oldName.' ← '.$new->name_ar.'. السبب: '.Str::limit($data['reason'], 200),
                'changed_by' => $request->user()?->id,
            ]);
            CustomRequestStore::query()->where('custom_request_id', $customRequest->id)->where('store_id', $oldStoreId)
                ->update(['status' => 'removed', 'removed_reason' => Str::limit($data['reason'], 290, '')]);
            CustomRequestStore::query()->updateOrCreate(
                ['custom_request_id' => $customRequest->id, 'store_id' => $new->id],
                ['status' => 'chosen', 'added_by' => 'admin', 'added_by_user_id' => $request->user()?->id, 'removed_reason' => null],
            );
            // The whole conversation moves to the new family's thread so it sees everything before and after.
            CustomMessage::query()->where('custom_request_id', $customRequest->id)->where('store_id', $oldStoreId)->update(['store_id' => $new->id]);
            CustomOffer::query()->where('custom_request_id', $customRequest->id)->where('store_id', $oldStoreId)
                ->where('status', 'accepted')->update(['store_id' => $new->id]);
            $this->service->system($customRequest, $new->id,
                'اعتذرت '.$oldName.' ('.Str::limit($data['reason'], 100).') وأضافت إدارة زاد سينك '.$new->name_ar.'. '.$priceLine, 'admin');
            $this->service->notifyCustomer($customRequest, 'تغيّرت الأسرة لطلبك', 'أضافت إدارة زاد سينك '.$new->name_ar.' لطلبك. '.$priceLine.' تقدر تلغي باسترداد كامل لو تبي.');
            $this->service->notifyFamily($new, $customRequest, 'طلب «على كيفك» محوّل لك', 'حوّلت لك الإدارة طلب '.$order->number.' بسعر '.$newPrice.' ر.س. اطّلع على المحادثة كاملة.');
        });

        return $this->show($customRequest->fresh());
    }

    /** Finance confirms a pending refund / platform top-up was done outside (payment provider, family payout). */
    public function adjustmentDone(Request $request, CustomRequest $customRequest, int $index): JsonResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:200']]);
        $list = array_values((array) ($customRequest->price_adjustments ?? []));
        abort_unless(isset($list[$index]) && ($list[$index]['status'] ?? '') === 'pending', 422, 'هذا البند مو معلّق.');
        $list[$index]['status'] = 'done';
        $list[$index]['done_at'] = now()->toIso8601String();
        $list[$index]['done_by'] = $request->user()?->name;
        $list[$index]['done_note'] = $data['note'] ?? null;
        $customRequest->forceFill(['price_adjustments' => $list])->save();
        if (($list[$index]['type'] ?? '') === 'refund') {
            $this->service->notifyCustomer($customRequest, 'رجّعنا لك فرق السعر', 'تم استرداد '.$list[$index]['amount'].' ر.س لطلبك '.$customRequest->number.'.');
        }

        return $this->show($customRequest->fresh());
    }

    /**
     * «مندوب خارجي طوارئ»: when no Zad driver can take it, the admin records an outside courier.
     * The customer sees the name and phone; the admin moves the order status from «الطلبات» as usual.
     */
    public function externalDriver(Request $request, CustomRequest $customRequest): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required_unless:remove,true', 'nullable', 'string', 'max:80'],
            'phone' => ['required_unless:remove,true', 'nullable', 'regex:/^05\d{8}$/'],
            'fee' => ['nullable', 'numeric', 'min:0', 'max:5000'],
            'note' => ['nullable', 'string', 'max:200'],
            'remove' => ['nullable', 'boolean'],
        ], ['phone.regex' => 'جوال المندوب يبدأ بـ 05 وعشرة أرقام.']);
        $order = $customRequest->order;
        abort_if($order === null, 422, 'الطلب لسه ما صار له فاتورة.');
        abort_if(in_array($order->status, [Order::STATUS_DELIVERED, Order::STATUS_COMPLETED, Order::STATUS_CANCELLED, Order::STATUS_REJECTED], true), 422, 'الطلب منتهي.');
        $value = ($data['remove'] ?? false) ? null : [
            'name' => $data['name'], 'phone' => $data['phone'], 'fee' => isset($data['fee']) ? (float) $data['fee'] : null,
            'note' => $data['note'] ?? null, 'at' => now()->toIso8601String(), 'by' => $request->user()?->name,
        ];
        $customRequest->forceFill(['external_driver' => $value])->save();
        OrderStatusHistory::query()->create([
            'order_id' => $order->id, 'from_status' => $order->status, 'to_status' => $order->status,
            'note' => $value ? 'مندوب خارجي طوارئ: '.$value['name'].' '.$value['phone'].($value['fee'] !== null ? ' — أجرة '.$value['fee'].' ر.س على زاد سينك' : '') : 'شيل المندوب الخارجي',
            'changed_by' => $request->user()?->id,
        ]);
        if ($value) {
            $store = $order->store_id ? Store::query()->find($order->store_id) : null;
            $this->service->system($customRequest, $order->store_id, 'مندوب التوصيل لطلبك: '.$value['name'].' ('.$value['phone'].').', 'admin');
            $this->service->notifyCustomer($customRequest, 'مندوب طلبك', $value['name'].' بيوصل طلبك '.$customRequest->number.'. جواله: '.$value['phone']);
            if ($store) {
                $this->service->notifyFamily($store, $customRequest, 'مندوب خارجي لطلب '.$order->number, $value['name'].' بيستلم الطلب منك. جواله: '.$value['phone']);
            }
        }

        return $this->show($customRequest->fresh());
    }

    public function close(Request $request, CustomRequest $customRequest): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:300']], ['reason.required' => 'اكتب سبب القفل.']);
        $this->service->refreshState($customRequest);
        if ($customRequest->status === 'paid') {
            throw ValidationException::withMessages(['reason' => ['الطلب مدفوع: الإلغاء والاسترداد من صفحة الطلبات والمدفوعات.']]);
        }
        DB::transaction(function () use ($customRequest, $data, $request): void {
            $customRequest->forceFill(['status' => 'closed', 'closed_reason' => Str::limit($data['reason'], 290, ''), 'closed_by_user_id' => $request->user()?->id])->save();
            CustomOffer::query()->where('custom_request_id', $customRequest->id)->where('status', 'active')->update(['status' => 'withdrawn']);
            if ($customRequest->order && $customRequest->order->payment_status !== Order::PAYMENT_PAID) {
                $customRequest->order->forceFill(['status' => Order::STATUS_CANCELLED])->save();
            }
            $this->service->system($customRequest, null, 'قفلت إدارة زاد سينك الطلب. السبب: '.Str::limit($data['reason'], 120), 'admin');
            $this->service->notifyCustomer($customRequest, 'تم قفل طلبك «على كيفك»', Str::limit($data['reason'], 120));
        });

        return $this->show($customRequest->fresh());
    }

    public function settings(Request $request): JsonResponse
    {
        if ($request->isMethod('get')) {
            return response()->json(['data' => $this->service->settings(), 'defaults' => CustomRequestService::DEFAULTS]);
        }
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'radius_km' => ['sometimes', 'numeric', 'min:1', 'max:200'],
            'max_families' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'min_lead_minutes' => ['sometimes', 'integer', 'min:15', 'max:4320'],
            'max_days_ahead' => ['sometimes', 'integer', 'min:1', 'max:90'],
            'min_budget' => ['sometimes', 'numeric', 'min:0', 'max:100000'],
            'voice_max_seconds' => ['sometimes', 'integer', 'min:5', 'max:120'],
            'offer_valid_minutes' => ['sometimes', 'integer', 'min:5', 'max:1440'],
            'payment_hold_minutes' => ['sometimes', 'integer', 'min:5', 'max:240'],
            'max_offers_per_family' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'request_ttl_minutes' => ['sometimes', 'integer', 'min:15', 'max:4320'],
            'max_open_per_customer' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'family_daily_limit' => ['sometimes', 'integer', 'min:1', 'max:500'],
            'over_budget_warn_percent' => ['sometimes', 'integer', 'min:0', 'max:1000'],
        ]);

        return response()->json(['data' => $this->service->saveSettings($data)]);
    }

    private function row(CustomRequest $r): array
    {
        return [
            'id' => $r->id,
            'number' => $r->number,
            'status' => $r->status,
            'description' => $r->description,
            'contact_phone' => $r->contact_phone,
            'delivery_at' => $r->delivery_at?->toIso8601String(),
            'budget_min' => (float) $r->budget_min,
            'budget_max' => (float) $r->budget_max,
            'is_open_request' => $r->target_store_id === null,
            'target_store' => $r->targetStore?->name_ar,
            'offers_count' => (int) ($r->offers_count ?? CustomOffer::query()->where('custom_request_id', $r->id)->count()),
            'participants_count' => (int) ($r->participants_count ?? CustomRequestStore::query()->where('custom_request_id', $r->id)->count()),
            'order' => $r->order ? [
                'id' => $r->order->id, 'number' => $r->order->number, 'status' => $r->order->status,
                'payment_status' => $r->order->payment_status, 'subtotal' => (float) $r->order->subtotal,
                'delivery_fee' => (float) $r->order->delivery_fee, 'total' => (float) $r->order->total, 'store_id' => $r->order->store_id,
            ] : null,
            'created_at' => $r->created_at?->toIso8601String(),
        ];
    }

    private function km(float $a, float $b, float $c, float $d): float
    {
        $r = 6371.0088;
        $x = sin(deg2rad($c - $a) / 2) ** 2 + cos(deg2rad($a)) * cos(deg2rad($c)) * sin(deg2rad($d - $b) / 2) ** 2;

        return round($r * 2 * atan2(sqrt($x), sqrt(1 - $x)), 2);
    }
}
