<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\CashierSelfOrder;
use App\Models\Store;
use App\Services\App\CashierSelfOrderService;
use App\Services\App\CashierStaffService;
use App\Services\App\CashierZadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The cashier's side of self-service ordering: see waiting orders, take one, mark it paid. */
class CashierSelfOrderController extends Controller
{
    public function __construct(
        private readonly CashierSelfOrderService $orders,
        private readonly CashierStaffService $staff,
        private readonly CashierZadService $cashier,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->orders->live($this->store($request))]);
    }

    public function update(Request $request, int $order): JsonResponse
    {
        $store = $this->store($request);
        $data = $request->validate([
            'status' => ['required', 'in:taken,paid,cancelled,waiting'],
            'sale_receipt_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $row = $this->orders->find($store, $order);
        $this->orders->setStatus($row, $data['status'], $data['sale_receipt_id'] ?? null);

        return response()->json([
            'message' => match ($data['status']) {
                CashierSelfOrder::PAID => 'تم تحصيل الطلب.',
                CashierSelfOrder::CANCELLED => 'تم إلغاء الطلب.',
                default => 'تم.',
            },
            'data' => $this->orders->live($store),
        ]);
    }

    public function settings(Request $request): JsonResponse
    {
        $ctx = $this->staff->resolve($request);
        abort_unless($ctx->isOwner(), 403, 'هذا للمالك فقط.');
        $store = $this->store($request);
        $enabled = $request->validate(['enabled' => ['required', 'boolean']])['enabled'];
        $store->forceFill(['self_order_enabled' => $enabled])->save();

        return response()->json(['message' => $enabled ? 'تم تفعيل الطلب الذاتي.' : 'تم إيقاف الطلب الذاتي.', 'data' => $this->orders->live($store->fresh())]);
    }

    private function store(Request $request): Store
    {
        abort_unless($this->orders->ready(), 503, 'الميزة قيد التجهيز، جرّب بعد دقائق.');
        $ctx = $this->staff->resolve($request);
        abort_unless($ctx->can('sell'), 403, 'ما عندك صلاحية البيع.');
        abort_unless(($this->cashier->entitlement($ctx->store->productiveFamily)['tier'] ?? null) === 'pro', 403, 'هذي الميزة ضمن كاشير زاد برو.');

        return $ctx->store;
    }
}
