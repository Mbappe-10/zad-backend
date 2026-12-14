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
            'status' => ['required_without_all:eta_minutes,action', 'in:taken,paid,cancelled,waiting'],
            'sale_receipt_id' => ['nullable', 'integer', 'min:1'],
            'eta_minutes' => ['nullable', 'integer', 'min:1', 'max:180'],
            'action' => ['nullable', 'in:ready,collected'],
        ]);
        $row = $this->orders->find($store, $order);
        if (isset($data['eta_minutes'])) {
            $this->orders->setEta($row, (int) $data['eta_minutes']);
        }
        if (($data['action'] ?? null) === 'ready') {
            $this->orders->markReady($row);
        }
        if (($data['action'] ?? null) === 'collected') {
            $this->orders->markCollected($row);
        }
        if (isset($data['status'])) {
            $this->orders->setStatus($row, $data['status'], $data['sale_receipt_id'] ?? null);
        }

        return response()->json([
            'message' => match (true) {
                ($data['action'] ?? null) === 'ready' => 'رنّ جوال العميل: طلبه جاهز.',
                ($data['action'] ?? null) === 'collected' => 'تم التسليم.',
                isset($data['eta_minutes']) => 'وصل العميل وقت التجهيز.',
                ($data['status'] ?? null) === CashierSelfOrder::PAID => 'تم تحصيل الطلب.',
                ($data['status'] ?? null) === CashierSelfOrder::CANCELLED => 'تم إلغاء الطلب.',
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
        $data = $request->validate([
            'enabled' => ['required_without_all:theme,look', 'boolean'],
            'theme' => ['required_without_all:enabled,look', 'string', \Illuminate\Validation\Rule::in(array_keys(CashierSelfOrderService::THEMES))],
            'look' => ['required_without_all:enabled,theme', 'string', \Illuminate\Validation\Rule::in(CashierSelfOrderService::LOOKS)],
        ]);
        $fill = [];
        if (array_key_exists('look', $data) && \Illuminate\Support\Facades\Schema::hasColumn('stores', 'self_order_look')) {
            $fill['self_order_look'] = $data['look'];
        }
        if (array_key_exists('enabled', $data)) {
            $fill['self_order_enabled'] = (bool) $data['enabled'];
        }
        if (array_key_exists('theme', $data)) {
            $fill['self_order_theme'] = $data['theme'];
        }
        $store->forceFill($fill)->save();
        $message = ! array_key_exists('enabled', $data)
            ? 'تم حفظ شكل المنيو ولونه. العملاء يشوفونه على طول.'
            : (($data['enabled'] ?? false) ? 'تم تفعيل الطلب الذاتي.' : 'تم إيقاف الطلب الذاتي.');

        return response()->json(['message' => $message, 'data' => $this->orders->live($store->fresh())]);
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
