<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Services\App\CashierContext;
use App\Services\App\CashierGrowthService;
use App\Services\App\CashierStaffService;
use App\Services\App\CashierZadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Loyalty, attendance, expenses and net profit (Cashier Zad Pro). */
class CashierGrowthController extends Controller
{
    public function __construct(
        private readonly CashierGrowthService $growth,
        private readonly CashierStaffService $staff,
        private readonly CashierZadService $cashier,
    ) {}

    public function loyalty(Request $request): JsonResponse
    {
        $store = $this->store($request, 'sell');
        $search = $request->validate(['q' => ['nullable', 'string', 'max:40']])['q'] ?? null;

        return response()->json(['data' => $this->growth->members($store, $search)]);
    }

    public function saveLoyalty(Request $request): JsonResponse
    {
        $store = $this->store($request, null, ownerOnly: true);
        $data = $request->validate([
            'active' => ['required', 'boolean'],
            'mode' => ['required', 'in:stamps,points'],
            'stamps_required' => ['required_if:mode,stamps', 'integer', 'min:2', 'max:100'],
            'stamp_reward_value' => ['required_if:mode,stamps', 'numeric', 'gt:0', 'max:10000'],
            'stamp_min_total' => ['sometimes', 'numeric', 'min:0', 'max:10000'],
            'points_per_riyal' => ['required_if:mode,points', 'numeric', 'gt:0', 'max:100'],
            'point_value' => ['required_if:mode,points', 'numeric', 'gt:0', 'max:100'],
            'min_redeem_points' => ['required_if:mode,points', 'integer', 'min:1', 'max:1000000'],
        ]);

        return response()->json(['message' => 'تم حفظ برنامج الولاء.', 'data' => $this->growth->saveProgram($store, $data)]);
    }

    public function lookup(Request $request): JsonResponse
    {
        $store = $this->store($request, 'sell');
        $data = $request->validate(['phone' => ['required_without:card', 'nullable', 'string', 'max:20'], 'card' => ['nullable', 'string', 'max:120']]);
        $phone = (string) ($data['phone'] ?? '');
        if (! empty($data['card'])) {
            $member = app(\App\Services\App\CashierPagerService::class)->memberByCard($store, $data['card']);
            abort_unless($member, 422, 'بطاقة الولاء هذي مو لمتجرك.');
            $phone = '0'.substr($member->phone, 3);
        }

        return response()->json(['data' => $this->growth->lookup($store, $phone)]);
    }

    /** The store's card design and the join QR to print at the counter. */
    public function loyaltyCard(Request $request): JsonResponse
    {
        $store = $this->store($request, 'sell');
        $pager = app(\App\Services\App\CashierPagerService::class);
        abort_unless($pager->ready(), 503, 'الميزة قيد التجهيز، جرّب بعد دقائق.');
        if ($request->isMethod('put')) {
            abort_unless($this->ctx($request)->isOwner(), 403, 'هذا للمالك فقط.');
            $color = $request->validate(['card_color' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/']])['card_color'];
            $pager->joinToken($store);
            DB::table('cashier_loyalty_programs')->where('store_id', $store->id)->update(['card_color' => strtoupper($color)]);
        }

        return response()->json(['data' => [
            'join_url' => $pager->joinUrl($store),
            'card_color' => DB::table('cashier_loyalty_programs')->where('store_id', $store->id)->value('card_color') ?: '#F6691E',
            'logo_url' => $pager->storeLogo($store),
        ]]);
    }

    /** Pager replacement: today's open orders. */
    public function orders(Request $request): JsonResponse
    {
        $store = $this->store($request, 'sell');
        $pager = app(\App\Services\App\CashierPagerService::class);
        abort_unless($pager->ready(), 503, 'الميزة قيد التجهيز، جرّب بعد دقائق.');

        return response()->json(['data' => $pager->live($store)]);
    }

    public function orderStatus(Request $request, int $receipt): JsonResponse
    {
        $store = $this->store($request, 'sell');
        $pager = app(\App\Services\App\CashierPagerService::class);
        $status = $request->validate(['status' => ['required', 'in:preparing,ready,collected']])['status'];
        $row = \App\Models\SaleReceipt::query()->where('store_id', $store->id)->findOrFail($receipt);
        $pager->setStatus($store, $row, $status);

        return response()->json(['message' => $status === 'ready' ? 'تم تنبيه العميل إن طلبه جاهز.' : 'تم التحديث.', 'data' => $pager->live($store)]);
    }

    /** The ring of the customer's phone when his order is ready (owner). */
    public function pagerTone(Request $request): JsonResponse
    {
        $store = $this->store($request, null, true);
        $pager = app(\App\Services\App\CashierPagerService::class);
        if ($request->isMethod('put')) {
            $tone = $request->validate(['tone' => ['required', 'string', 'in:'.implode(',', array_keys(\App\Services\App\CashierPagerService::TONES))]])['tone'];
            $store->forceFill(['pager_tone' => $tone])->save();
        }

        return response()->json([
            'message' => $request->isMethod('put') ? 'تم اعتماد رنة البيجر لكل عملائك.' : null,
            'data' => $pager->toneSettings($store->refresh()),
        ]);
    }

    /** «تقييمات قوقل» (owner): the shop's Google review link and what its customers said. */
    public function reviews(Request $request): JsonResponse
    {
        $store = $this->store($request, null, true);
        $reviews = app(\App\Services\App\CashierReviewService::class);
        abort_unless($reviews->available($store), 403, 'هذي الميزة غير متاحة لحسابك.');
        $message = null;
        if ($request->isMethod('put')) {
            $url = trim((string) ($request->validate(['url' => ['present', 'nullable', 'string', 'max:500']])['url'] ?? ''));
            $clean = $url === '' ? null : \App\Services\App\CashierReviewService::cleanUrl($url);
            abort_if($url !== '' && $clean === null, 422, 'هذا مو رابط قوقل ماب. انسخه من ملف محلك في قوقل وألصقه هنا.');
            $reviews->save($store, $clean);
            $message = $clean ? 'تم الحفظ. يظهر لكل عميل بعد ما يستلم طلبه.' : 'تم إيقاف طلب التقييم.';
        }

        return response()->json(['message' => $message, 'data' => $reviews->settings($store->refresh())]);
    }

    public function attendance(Request $request): JsonResponse
    {
        $store = $this->store($request, 'reports');
        $days = (int) ($request->validate(['days' => ['nullable', 'integer', 'in:1,7,30,90']])['days'] ?? 7);

        return response()->json(['data' => $this->growth->attendance($store, $days)]);
    }

    public function expenses(Request $request): JsonResponse
    {
        $store = $this->store($request, 'reports');

        return response()->json(['data' => $this->growth->expenses($store, $this->month($request))]);
    }

    public function storeExpense(Request $request): JsonResponse
    {
        $store = $this->store($request, 'reports');
        $data = $request->validate([
            'category' => ['required', 'in:'.implode(',', array_keys(CashierGrowthService::EXPENSE_CATEGORIES))],
            'amount' => ['required', 'numeric', 'gt:0', 'max:10000000'],
            'spent_on' => ['required', 'date', 'before_or_equal:'.now(CashierGrowthService::TZ)->addDay()->toDateString()],
            'method' => ['sometimes', 'in:cash,transfer,card'],
            'note' => ['nullable', 'string', 'max:200'],
            'period_from' => ['nullable', 'date', 'required_with:period_to'],
            'period_to' => ['nullable', 'date', 'after_or_equal:period_from'],
        ]);
        if (! \Illuminate\Support\Facades\Schema::hasColumn('cashier_expenses', 'period_from')) {
            unset($data['period_from'], $data['period_to']);
        }
        $id = DB::table('cashier_expenses')->insertGetId($data + [
            'store_id' => $store->id, 'method' => $data['method'] ?? 'cash', 'created_by' => $request->user()?->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return response()->json(['message' => 'تم تسجيل المصروف.', 'data' => ['id' => $id]], 201);
    }

    /** «خلصت الأسطوانة»: the day it ran out, so its cost spreads over the days it served. */
    public function finishExpense(Request $request, int $expense): JsonResponse
    {
        $store = $this->store($request, 'reports');
        $row = DB::table('cashier_expenses')->where('store_id', $store->id)->where('id', $expense)->first();
        abort_unless($row !== null, 404);
        $from = substr((string) ($row->period_from ?? $row->spent_on), 0, 10);
        $data = $request->validate(['finished_on' => ['required', 'date', 'after_or_equal:'.$from]]);
        DB::table('cashier_expenses')->where('id', $row->id)->update(['period_from' => $from, 'period_to' => $data['finished_on'], 'updated_at' => now()]);

        return response()->json(['message' => 'تم توزيع المصروف على أيامه.']);
    }

    public function deleteExpense(Request $request, int $expense): JsonResponse
    {
        $store = $this->store($request, 'reports');
        $deleted = DB::table('cashier_expenses')->where('store_id', $store->id)->where('id', $expense)->delete();
        abort_unless($deleted > 0, 404);

        return response()->json(['message' => 'تم حذف المصروف.']);
    }

    public function profit(Request $request): JsonResponse
    {
        $store = $this->store($request, 'reports');

        $profit = $this->growth->profit($store, $this->month($request));
        if (! app(\App\Services\App\CashierStaffService::class)->resolve($request)->isOwner()) {
            unset($profit['waste_cost']); // the waste figures are the owner's
        }

        return response()->json(['data' => $profit]);
    }

    private function month(Request $request): string
    {
        $month = $request->validate(['month' => ['nullable', 'date_format:Y-m']])['month'] ?? null;

        return $month ?: now(CashierGrowthService::TZ)->format('Y-m');
    }

    private function store(Request $request, ?string $permission, bool $ownerOnly = false): Store
    {
        abort_unless($this->growth->ready(), 503, 'الميزة قيد التجهيز، جرّب بعد دقائق.');
        $ctx = $this->ctx($request);
        if ($ownerOnly) {
            abort_unless($ctx->isOwner(), 403, 'هذا للمالك فقط.');
        } elseif ($permission) {
            abort_unless($ctx->can($permission), 403, 'ما عندك صلاحية.');
        }
        abort_unless(($this->cashier->entitlement($ctx->store->productiveFamily)['tier'] ?? null) === 'pro', 403, 'هذي الميزة ضمن كاشير زاد برو.');

        return $ctx->store;
    }

    private function ctx(Request $request): CashierContext
    {
        return $this->staff->resolve($request);
    }
}
