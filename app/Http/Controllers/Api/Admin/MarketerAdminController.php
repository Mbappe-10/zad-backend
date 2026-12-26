<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\App\MarketerController;
use App\Http\Controllers\Controller;
use App\Models\Marketer;
use App\Models\MarketerSetting;
use App\Models\MarketMessageSetting;
use App\Models\PlatformAuditLog;
use App\Services\Market\MarketOfferService;
use App\Services\Marketers\MarketerCouponService;
use App\Services\Marketers\MarketerLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Owner only: every marketer from the moment he registers, his coupon, his orders and what he is owed. */
final class MarketerAdminController extends Controller
{
    public function __construct(private readonly MarketerLedger $ledger, private readonly MarketerCouponService $coupons) {}

    public function index(MarketOfferService $offers): JsonResponse
    {
        $rows = Marketer::query()->with('user')->orderByDesc('id')->get()->map(fn (Marketer $m): array => $this->row($m));
        $sum = fn (string $key): float => round((float) $rows->sum(fn (array $r): float => (float) $r['summary'][$key]), 2);
        $contract = MarketerController::contract();

        return response()->json(['data' => ['settings' => MarketerSetting::current(), 'gateway_fee' => MarketMessageSetting::current()->gateway_fee,
            'lowest_commission_percent' => $offers->lowestCommissionPercent(),
            'contract' => $contract === null ? null : ['title' => $contract->title, 'version' => $contract->version],
            'totals' => ['marketers' => $rows->count(), 'active' => $rows->where('status', 'active')->count(), 'uses' => (int) $sum('uses'), 'sales' => $sum('sales'),
                'discounts' => $sum('discounts'), 'commission' => $sum('commission'), 'pending' => $sum('pending'), 'rewards' => $sum('rewards'),
                'paid_out' => $sum('paid_out'), 'balance' => $sum('balance'), 'zad_profit' => $sum('zad_profit')],
            'marketers' => $rows]]);
    }

    public function show(Marketer $marketer): JsonResponse
    {
        return response()->json(['data' => [...$this->row($marketer), 'orders' => $this->ledger->lines($marketer)->take(300)->values(),
            'rewards' => DB::table('marketer_rewards')->where('marketer_id', $marketer->id)->orderByDesc('id')->get(['month', 'goal', 'amount', 'voided_at']),
            'payouts' => DB::table('marketer_payouts')->where('marketer_id', $marketer->id)->orderByDesc('id')->get(['id', 'amount', 'reference', 'note', 'created_at'])]]);
    }

    public function update(Request $request, Marketer $marketer): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['active', 'suspended', 'cancelled'])],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
            'nickname' => ['sometimes', 'string', 'min:2', 'max:40'],
            'coupon_on' => ['sometimes', 'boolean'],
            'code' => ['sometimes', 'string', 'max:40'],
            'discount_percent' => ['sometimes', 'numeric', 'min:0.5', 'max:50'],
            'discount_cap' => ['sometimes', 'numeric', 'min:1', 'max:500'],
            'min_subtotal' => ['sometimes', 'numeric', 'min:1', 'max:10000'],
            'share_percent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'new_coupon' => ['sometimes', 'boolean'],
        ]);
        $before = $marketer->only(['status', 'coupon_code', 'coupon_on', 'terms', 'nickname']);

        DB::transaction(function () use ($marketer, $data): void {
            if (($data['status'] ?? null) === 'active' && $marketer->terms === null) {
                throw ValidationException::withMessages(['status' => ['ما وقّع العقد للحين، فما يتفعّل.']]);
            }
            $marketer->fill(array_intersect_key($data, array_flip(['status', 'note', 'nickname', 'coupon_on'])));
            $terms = array_intersect_key($data, array_flip(['discount_percent', 'discount_cap', 'min_subtotal', 'share_percent']));
            if ($terms !== []) {
                $marketer->terms = [...$marketer->agreed(), ...$terms];
            }
            $marketer->save();
            if (! empty($data['new_coupon'])) {
                $this->coupons->release($marketer);
            } elseif (isset($data['code']) && $marketer->coupon_code !== null && $this->coupons->clean($data['code']) !== $marketer->coupon_code) {
                $code = $this->coupons->clean($data['code']);
                MarketerSetting::query()->orderBy('id')->lockForUpdate()->first();
                if ($why = $this->coupons->problem($code, $marketer->id)) {
                    throw ValidationException::withMessages(['code' => [$why]]);
                }
                \App\Models\PlatformRecord::query()->whereKey($marketer->coupon_record_id)->update(['external_key' => $code]);
                $marketer->update(['coupon_code' => $code]);
            }
            $this->coupons->sync($marketer->refresh());
        });
        $this->audit($request, $marketer, 'marketer.update', $before, $marketer->only(array_keys($before)));

        return response()->json(['message' => 'انحفظ، ويسري على الطلبات الجديدة.', 'data' => $this->row($marketer->refresh())]);
    }

    /** Records a transfer the owner already made at the bank. It moves no money. */
    public function payout(Request $request, Marketer $marketer): JsonResponse
    {
        $data = $request->validate(['amount' => ['required', 'numeric', 'min:0.01', 'max:1000000'], 'reference' => ['required', 'string', 'max:80'],
            'note' => ['nullable', 'string', 'max:300']]);
        DB::transaction(function () use ($request, $marketer, $data): void {
            Marketer::query()->whereKey($marketer->id)->lockForUpdate()->first();
            if (DB::table('marketer_payouts')->where('marketer_id', $marketer->id)->where('reference', trim($data['reference']))->exists()) {
                throw ValidationException::withMessages(['reference' => ['هذا التحويل مسجّل من قبل.']]);
            }
            $balance = $this->ledger->summary($marketer)['balance'];
            if ((float) $data['amount'] > $balance) {
                throw ValidationException::withMessages(['amount' => ['رصيده الثابت '.MarketerLedger::money($balance).' ريال، والمبلغ أكبر منه.']]);
            }
            DB::table('marketer_payouts')->insert(['marketer_id' => $marketer->id, 'amount' => round((float) $data['amount'], 2),
                'reference' => trim($data['reference']), 'note' => $data['note'] ?? null, 'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);
        });
        $this->audit($request, $marketer, 'marketer.payout', [], $data);

        return response()->json(['message' => 'انسجّل التحويل.', 'data' => $this->row($marketer->refresh())], 201);
    }

    public function settings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'], 'registration_open' => ['sometimes', 'boolean'], 'messages_enabled' => ['sometimes', 'boolean'],
            'discount_percent' => ['sometimes', 'numeric', 'min:0.5', 'max:50'], 'discount_cap' => ['sometimes', 'numeric', 'min:1', 'max:500'],
            'min_subtotal' => ['sometimes', 'numeric', 'min:1', 'max:10000'], 'share_percent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'min_payout' => ['sometimes', 'numeric', 'min:1', 'max:10000'],
            'goals' => ['sometimes', 'array', 'max:6'], 'goals.*.orders' => ['required', 'integer', 'min:1', 'max:100000', 'distinct'],
            'goals.*.amount' => ['required', 'numeric', 'min:0', 'max:10000'],
            'messages' => ['sometimes', 'array:'.implode(',', array_keys(MarketerSetting::MESSAGES))], 'messages.*' => ['required', 'string', 'max:180'],
        ]);
        if (($data['enabled'] ?? false) && MarketerController::contract() === null) {
            throw ValidationException::withMessages(['enabled' => ['انشر عقد «مسوّق بالعمولة» من الحوكمة أول. الموجود مسودة وتحتاج مراجعة محامي.']]);
        }
        $settings = MarketerSetting::current();
        $before = $settings->only(array_keys($data));
        if (isset($data['messages'])) {
            $data['messages'] = [...MarketerSetting::MESSAGES, ...($settings->messages ?? []), ...$data['messages']];
        }
        $settings->update($data);
        $this->audit($request, null, 'marketer.settings', $before, $data);

        return response()->json(['message' => 'انحفظت الإعدادات.', 'data' => $settings->refresh()]);
    }

    private function row(Marketer $m): array
    {
        return [...$m->only(['id', 'name', 'nickname', 'phone', 'status', 'coupon_code', 'coupon_on', 'note']), 'email' => $m->user?->email,
            'terms' => $m->agreed(), 'signed' => $m->terms !== null, 'last_seen_at' => $m->last_seen_at?->toIso8601String(),
            'created_at' => $m->created_at?->toIso8601String(), 'summary' => $this->ledger->summary($m)];
    }

    private function audit(Request $request, ?Marketer $m, string $action, array $before, array $after): void
    {
        PlatformAuditLog::query()->create(['user_id' => $request->user()->id, 'resource' => 'marketers', 'record_id' => $m?->id, 'action' => $action,
            'before' => $before, 'after' => $after, 'ip_address' => $request->ip(), 'user_agent' => (string) $request->userAgent()]);
    }
}
