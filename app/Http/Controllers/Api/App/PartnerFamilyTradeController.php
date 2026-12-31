<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\PartnerFamily;
use App\Models\PartnerFamilyProduct;
use App\Models\PartnerSale;
use App\Models\PartnerSupplyRequest;
use App\Services\Partners\PartnerTradeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Family portal: «منتجاتي», supply requests to the partner, and «مبيعاتي» (every sale, live). */
class PartnerFamilyTradeController extends Controller
{
    public function __construct(private readonly PartnerTradeService $trade) {}

    public function products(Request $request): JsonResponse
    {
        $family = $this->family($request);

        return response()->json(['data' => PartnerFamilyProduct::query()->where('partner_family_id', $family->id)
            ->orderBy('name')->get()->map(fn ($p) => $this->trade->productPayload($p))->values()]);
    }

    public function storeProduct(Request $request): JsonResponse
    {
        $family = $this->family($request);
        abort_unless($family->status === 'active', 403, 'إضافة المنتجات تتفعّل بعد ما يوافق '.\App\Services\Partners\PartnerFamilyService::displayName($family->partner_account_id).' على حسابك.');
        $p = $this->trade->saveProduct($family, $this->input($request, true), $request->file('image'), 'family');

        return response()->json(['data' => $this->trade->productPayload($p)], 201);
    }

    public function updateProduct(Request $request, int $product): JsonResponse
    {
        $family = $this->family($request);
        $row = PartnerFamilyProduct::query()->whereKey($product)->where('partner_family_id', $family->id)->firstOrFail();
        $p = $this->trade->saveProduct($family, $this->input($request, false), $request->file('image'), 'family', $row);

        return response()->json(['data' => $this->trade->productPayload($p)]);
    }

    public function supply(Request $request): JsonResponse
    {
        $family = $this->family($request);

        return response()->json(['data' => PartnerSupplyRequest::query()->with('items')->where('partner_family_id', $family->id)
            ->latest('id')->limit(100)->get()->map(fn ($r) => $this->trade->supplyPayload($r))->values()]);
    }

    public function storeSupply(Request $request): JsonResponse
    {
        $family = $this->family($request);
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:10000'],
            'items.*.expires_on' => ['nullable', 'date', 'after_or_equal:today'],
            'note' => ['nullable', 'string', 'max:300'],
        ], [
            'items.required' => 'اختيار منتج واحد على الأقل مطلوب.', 'items.*.qty.min' => 'الكمية لازم تكون 1 أو أكثر.',
            'items.*.expires_on.after_or_equal' => 'تاريخ الصلاحية لازم يكون اليوم أو بعده.',
        ]);
        $r = $this->trade->requestSupply($family, $data['items'], $data['note'] ?? null);

        return response()->json(['data' => $this->trade->supplyPayload($r->load('items')),
            'message' => 'وصل التوريد لـ '.\App\Services\Partners\PartnerFamilyService::displayName($family->partner_account_id).'.'], 201);
    }

    /**
     * «توريد منتج»: one step for the family. A new product (picture, name, description, price) or one it already
     * supplies, with the quantity and expiry; it goes to the partner's stock keeper, who approves it into stock
     * (and, if it chooses, the store). Nothing is on sale before that approval.
     */
    public function supplyProduct(Request $request): JsonResponse
    {
        $family = $this->family($request);
        $name = \App\Services\Partners\PartnerFamilyService::displayName($family->partner_account_id);
        abort_unless($family->status === 'active', 403, 'التوريد يتفعّل بعد ما يوافق '.$name.' على حسابك.');
        $existing = $request->filled('product_id')
            ? PartnerFamilyProduct::query()->whereKey((int) $request->input('product_id'))->where('partner_family_id', $family->id)->firstOrFail()
            : null;
        $data = $this->input($request, $existing === null);
        if ($existing === null && ! $request->hasFile('image')) {
            throw \Illuminate\Validation\ValidationException::withMessages(['image' => ['صورة المنتج مطلوبة.']]);
        }
        $more = $request->validate([
            'qty' => ['required', 'integer', 'min:1', 'max:10000'],
            'expires_on' => ['nullable', 'date', 'after_or_equal:today'],
            'note' => ['nullable', 'string', 'max:300'],
        ], ['qty.required' => 'الكمية مطلوبة.', 'qty.min' => 'الكمية لازم تكون 1 أو أكثر.',
            'expires_on.after_or_equal' => 'تاريخ الصلاحية لازم يكون اليوم أو بعده.']);
        $r = \Illuminate\Support\Facades\DB::transaction(function () use ($family, $data, $request, $existing, $more) {
            $p = $this->trade->saveProduct($family, $existing ? array_filter($data, fn ($v) => $v !== null) : $data + ['is_active' => true],
                $request->file('image'), 'family', $existing);

            return $this->trade->requestSupply($family, [['product_id' => $p->id, 'qty' => (int) $more['qty'], 'expires_on' => $more['expires_on'] ?? null]],
                $more['note'] ?? null);
        });

        return response()->json(['data' => $this->trade->supplyPayload($r->load('items')),
            'message' => 'وصل التوريد لـ '.$name.'. ينضاف للمخزون والمتجر بعد ما يعتمده.'], 201);
    }

    public function sales(Request $request): JsonResponse
    {
        $family = $this->family($request);
        $f = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);
        $rows = PartnerSale::query()->with('items')->where('partner_family_id', $family->id)
            ->when($f['from'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', \Illuminate\Support\Carbon::parse($v, 'Asia/Riyadh')->startOfDay()->utc()))
            ->when($f['to'] ?? null, fn ($q, $v) => $q->where('created_at', '<=', \Illuminate\Support\Carbon::parse($v, 'Asia/Riyadh')->endOfDay()->utc()))
            ->latest('id')->limit(2000)->get();
        $today = $rows->filter(fn ($s) => $s->created_at?->isToday());

        return response()->json([
            'data' => $rows->map(fn ($s) => $this->trade->salePayload($s))->values(),
            'summary' => [
                'today_total' => (float) $today->sum('total'),
                'today_count' => $today->count(),
                'all_total' => (float) $rows->sum('total'),
                'items_sold' => (int) $rows->flatMap->items->sum('qty'),
            ],
        ]);
    }

    public function requestSettlement(Request $request): JsonResponse
    {
        $note = $request->validate(['note' => ['nullable', 'string', 'max:300']])['note'] ?? null;
        $r = app(\App\Services\Partners\PartnerFinanceService::class)->requestSettlement($this->family($request), $note);

        return response()->json(['data' => ['amount' => (float) $r->amount], 'message' => 'وصل طلب التسوية للشريك.'], 201);
    }

    public function approveStatement(Request $request, int $settlement): JsonResponse
    {
        $data = $request->validate(['signature' => ['required', 'string', 'max:400000'], 'accepted' => ['accepted']],
            ['accepted.accepted' => 'الموافقة على الكشف مطلوبة.', 'signature.required' => 'التوقيع مطلوب.']);
        app(\App\Services\Partners\PartnerSettlementService::class)->approveStatement($this->family($request), $settlement, $data['signature'], $request->ip());

        return response()->json(['message' => 'تمت موافقتك على الكشف. هذي موافقة على المبالغ، مو إقرار استلام.']);
    }

    public function disputeStatement(Request $request, int $settlement): JsonResponse
    {
        $reason = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300']], ['reason.required' => 'سبب الاعتراض مطلوب.'])['reason'];
        app(\App\Services\Partners\PartnerSettlementService::class)->disputeStatement($this->family($request), $settlement, $reason, $request->ip());

        return response()->json(['message' => 'وصل اعتراضك للشريك.']);
    }

    public function statementLines(Request $request, int $settlement): JsonResponse
    {
        $family = $this->family($request);
        $s = \App\Models\PartnerSettlement::query()->whereKey($settlement)->where('partner_account_id', $family->partner_account_id)->firstOrFail();
        abort_unless(collect($s->families)->contains('family_id', $family->id), 404);

        return response()->json(['data' => app(\App\Services\Partners\PartnerFinanceService::class)->statementLines($s, $family->id)]);
    }

    public function receipt(Request $request, int $settlement): JsonResponse
    {
        $family = $this->family($request);
        $s = \App\Models\PartnerSettlement::query()->whereKey($settlement)->where('partner_account_id', $family->partner_account_id)->firstOrFail();
        abort_unless(collect($s->families)->contains('family_id', $family->id), 404);

        return response()->json(['data' => app(\App\Services\Partners\PartnerFinanceService::class)->receiptDocument($s, $family->id)]);
    }

    public function cancelRequest(Request $request): JsonResponse
    {
        app(\App\Services\Partners\PartnerFinanceService::class)->cancelRequest($this->family($request));

        return response()->json(['message' => 'انلغى طلب التسوية.']);
    }

    public function cancelSupply(Request $request, int $supply): JsonResponse
    {
        $this->trade->cancelSupply($this->family($request), $supply);

        return response()->json(['message' => 'انلغى طلب التوريد.']);
    }

    public function returns(Request $request): JsonResponse
    {
        $family = $this->family($request);
        $svc = app(\App\Services\Partners\PartnerReturnService::class);
        $rows = \App\Models\PartnerReturn::query()->with('items')->where('partner_family_id', $family->id)->latest('id')->limit(300)->get();

        return response()->json(['data' => $rows->map(fn ($r) => $svc->payload($r))->values()]);
    }

    public function acknowledge(Request $request, int $settlement): JsonResponse
    {
        $data = $request->validate([
            'signature' => ['required', 'string', 'max:400000'],
            'accepted' => ['accepted'],
        ], ['accepted.accepted' => 'الإقرار باستلام المبلغ مطلوب.', 'signature.required' => 'التوقيع مطلوب.']);
        $ack = app(\App\Services\Partners\PartnerFinanceService::class)->acknowledge($this->family($request), $settlement, $data['signature'], $request->ip());

        return response()->json(['data' => ['signed_at' => $ack->signed_at?->toIso8601String()], 'message' => 'تم توقيع إقرار الاستلام.']);
    }

    public function insights(Request $request): JsonResponse
    {
        return response()->json(['data' => app(\App\Services\Partners\PartnerFinanceService::class)->insights($this->family($request))]);
    }

    public function notifications(Request $request): JsonResponse
    {
        $family = $this->family($request);
        $rows = \App\Models\PartnerFamilyNotification::query()->where('partner_family_id', $family->id)->latest('id')->limit(100)->get();

        return response()->json([
            'data' => $rows->map(fn ($n) => [
                'id' => $n->id, 'type' => $n->type, 'title' => $n->title, 'body' => $n->body,
                'read' => $n->read_at !== null, 'at' => $n->created_at?->toIso8601String(),
            ])->values(),
            'unread' => \App\Models\PartnerFamilyNotification::query()->where('partner_family_id', $family->id)->whereNull('read_at')->count(),
        ]);
    }

    public function readNotifications(Request $request): JsonResponse
    {
        \App\Models\PartnerFamilyNotification::query()->where('partner_family_id', $this->family($request)->id)
            ->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['message' => 'تم.']);
    }

    /** «مستحقاتي»: what the partner owes me now, what it paid, and each payment. */
    public function dues(Request $request): JsonResponse
    {
        return response()->json(['data' => app(\App\Services\Partners\PartnerFinanceService::class)->familyDues($this->family($request))]);
    }

    private function input(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return $request->validate([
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

    private function family(Request $request): PartnerFamily
    {
        return $request->attributes->get('partner_family');
    }
}
