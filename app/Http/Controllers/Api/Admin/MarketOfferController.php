<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\MarketMessageSetting;
use App\Models\MarketOffer;
use App\Services\Market\MarketOfferAdvisor;
use App\Services\Market\MarketOfferService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Owner only: the market's messages and automatic offers. */
final class MarketOfferController extends Controller
{
    public function __construct(private readonly MarketOfferService $offers) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => [
            'settings' => MarketMessageSetting::current(),
            'pages' => MarketMessageSetting::PAGES,
            'lowest_commission_percent' => $this->offers->lowestCommissionPercent(),
            'offers' => MarketOffer::query()->orderByDesc('is_active')->orderBy('sort_order')->orderBy('id')->get()
                ->map(fn (MarketOffer $o) => $this->row($o)),
            'cart_results' => app(\App\Services\Market\CartReminderService::class)->results(),
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $offer = new MarketOffer($this->validated($request) + ['created_by' => $request->user()->id]);
        $offer->is_active = $request->boolean('is_active');
        $this->assertSafe($offer);
        $offer->sort_order = (int) MarketOffer::query()->max('sort_order') + 1;
        $offer->save();

        return response()->json(['message' => 'انحفظ العرض.', 'data' => $this->row($offer->refresh())], 201);
    }

    public function update(Request $request, MarketOffer $offer): JsonResponse
    {
        $offer->fill($this->validated($request, $offer));
        if ($request->has('is_active')) {
            $offer->is_active = $request->boolean('is_active');
        }
        $this->assertSafe($offer);
        $offer->save();

        return response()->json(['message' => 'تم التحديث.', 'data' => $this->row($offer->refresh())]);
    }

    /** Hides the offer. Orders that used it keep their record. */
    public function destroy(MarketOffer $offer): JsonResponse
    {
        $offer->update(['is_active' => false]);
        $offer->delete();

        return response()->json(['message' => 'انحذف العرض من القائمة. الطلبات السابقة ما تتأثر.']);
    }

    public function settings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'first_seconds' => ['sometimes', 'integer', 'min:0', 'max:60'],
            'page_seconds' => ['sometimes', 'integer', 'min:1', 'max:60'],
            'stay_seconds' => ['sometimes', 'integer', 'min:3', 'max:20'],
            'every_seconds' => ['sometimes', 'integer', 'min:15', 'max:3600'],
            'pages' => ['sometimes', 'array'],
            'pages.*' => [Rule::in(MarketMessageSetting::PAGES)],
            'gateway_fee' => ['sometimes', 'numeric', 'min:0', 'max:50'],
            'cart_enabled' => ['sometimes', 'boolean'],
            'cart_after_minutes' => ['sometimes', 'integer', 'min:15', 'max:1440'],
            'cart_every_days' => ['sometimes', 'integer', 'min:1', 'max:365'],
            'cart_from_hour' => ['sometimes', 'integer', 'min:0', 'max:23'],
            'cart_to_hour' => ['sometimes', 'integer', 'min:1', 'max:24'],
            'cart_title' => ['sometimes', 'string', 'max:80'],
            'cart_body' => ['sometimes', 'string', 'max:160'],
            'cart_offer_enabled' => ['sometimes', 'boolean'],
            'cart_offer_text' => ['sometimes', 'string', 'max:160'],
            'cart_min_subtotal' => ['sometimes', 'numeric', 'min:1', 'max:100000'],
            'cart_delivery_cap' => ['sometimes', 'numeric', 'min:1', 'max:1000'],
            'cart_offer_days' => ['sometimes', 'integer', 'min:1', 'max:30'],
        ]);
        $settings = MarketMessageSetting::current();
        $settings->fill($data);
        if ($settings->cart_to_hour <= $settings->cart_from_hour) {
            throw ValidationException::withMessages(['cart_to_hour' => ['وقت النهاية لازم يكون بعد وقت البداية.']]);
        }
        if ($settings->cart_offer_enabled) {
            $profit = $this->offers->lowestProfit('delivery', $settings->cart_min_subtotal, $settings->cart_delivery_cap);
            if ($profit < 0) {
                throw ValidationException::withMessages(['cart_min_subtotal' => ['عرض السلة يخسّرك '.number_format(-$profit, 2).' ريال في أقل طلب. ارفع أقل طلب أو نزّل اللي تتحمله.']]);
            }
        }
        $settings->save();

        return response()->json(['message' => 'انحفظت الإعدادات.', 'data' => $settings->refresh()]);
    }

    /** What a code really left for ZAD Sync on its paid orders: commission − gateway − its discount − the marketer. */
    public function couponProfit(Request $request, \App\Services\Market\CouponProfitService $profit): JsonResponse
    {
        $code = $request->validate(['code' => ['required', 'string', 'max:80']])['code'];

        return response()->json(['data' => $profit->report($code)]);
    }

    public function suggestions(Request $request, MarketOfferAdvisor $advisor): JsonResponse
    {
        $data = $request->validate([
            'count' => ['nullable', 'integer', 'min:1', 'max:8'],
            'topic' => ['nullable', Rule::in(['delivery', 'occasion', 'new', 'quiet', 'free'])],
            'day' => ['nullable', 'integer', 'min:0', 'max:6'],
        ]);

        return response()->json(['data' => $advisor->suggest((int) ($data['count'] ?? 5), $data['topic'] ?? null, isset($data['day']) ? (int) $data['day'] : null)]);
    }

    private function validated(Request $request, ?MarketOffer $offer = null): array
    {
        $need = $offer === null ? 'required' : 'sometimes';
        $data = $request->validate([
            'kind' => [$need, Rule::in(MarketOffer::KINDS)],
            'title' => [$need, 'string', 'max:80'],
            'subtitle' => ['nullable', 'string', 'max:120'],
            'details' => ['nullable', 'string', 'max:240'],
            'min_subtotal' => ['sometimes', 'numeric', 'min:0', 'max:100000'],
            'min_items' => ['sometimes', 'integer', 'min:0', 'max:100'],
            'percent' => ['nullable', 'numeric', 'min:0.5', 'max:100'],
            'max_cost' => ['sometimes', 'numeric', 'min:0', 'max:10000'],
            'days' => ['nullable', 'array'],
            'days.*' => ['integer', 'min:0', 'max:6'],
            'first_order_only' => ['sometimes', 'boolean'],
            'max_orders' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
        ]);
        $starts = $data['starts_on'] ?? $offer?->starts_on?->toDateString();
        $ends = $data['ends_on'] ?? $offer?->ends_on?->toDateString();
        if ($starts && $ends && $ends < $starts) {
            throw ValidationException::withMessages(['ends_on' => ['تاريخ النهاية قبل البداية.']]);
        }

        return $data;
    }

    /** A losing offer can be saved as a draft but never switched on. */
    private function assertSafe(MarketOffer $offer): void
    {
        if ($offer->kind === 'percent' && ! $offer->percent) {
            throw ValidationException::withMessages(['percent' => ['اكتب نسبة الخصم.']]);
        }
        if ($offer->kind !== 'message' && $offer->max_cost <= 0) {
            throw ValidationException::withMessages(['max_cost' => ['اكتب أقصى مبلغ تتحمله زاد في الطلب.']]);
        }
        if (! $offer->is_active || $offer->kind === 'message') {
            return;
        }
        $profit = $this->offers->lowestProfit($offer->kind, (float) $offer->min_subtotal, (float) $offer->max_cost, $offer->percent);
        if ($profit < 0) {
            throw ValidationException::withMessages(['min_subtotal' => [
                'هذا العرض يخسّرك '.number_format(-$profit, 2).' ريال في أقل طلب (أقل عمولة عندك '.$this->offers->lowestCommissionPercent().'٪). ارفع أقل طلب أو نزّل اللي تتحمله.',
            ]]);
        }
    }

    private function row(MarketOffer $o): array
    {
        return [...$o->only(['id', 'kind', 'title', 'subtitle', 'details', 'min_subtotal', 'min_items', 'percent', 'max_cost', 'days',
            'first_order_only', 'max_orders', 'is_active', 'sort_order']),
            'starts_on' => $o->starts_on?->toDateString(), 'ends_on' => $o->ends_on?->toDateString(),
            'lowest_profit' => $o->kind === 'message' ? null : $this->offers->lowestProfit($o->kind, (float) $o->min_subtotal, (float) $o->max_cost, $o->percent),
            'results' => $this->offers->results($o)];
    }
}
