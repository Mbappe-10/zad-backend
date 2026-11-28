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
        $phone = (string) $request->validate(['phone' => ['required', 'string', 'max:20']])['phone'];

        return response()->json(['data' => $this->growth->lookup($store, $phone)]);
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
        ]);
        $id = DB::table('cashier_expenses')->insertGetId($data + [
            'store_id' => $store->id, 'method' => $data['method'] ?? 'cash', 'created_by' => $request->user()?->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return response()->json(['message' => 'تم تسجيل المصروف.', 'data' => ['id' => $id]], 201);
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

        return response()->json(['data' => $this->growth->profit($store, $this->month($request))]);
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
