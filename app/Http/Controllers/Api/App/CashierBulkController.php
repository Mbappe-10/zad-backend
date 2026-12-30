<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\CashierBulkOrder;
use App\Services\App\CashierBulkService;
use App\Services\App\CashierContext;
use App\Services\App\CashierStaffService;
use App\Services\SaleReceiptService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** «طلبات الكميات» at the cashier: order for later, deposit, the rest, delivery. */
class CashierBulkController extends Controller
{
    public function __construct(
        private readonly CashierBulkService $bulk,
        private readonly CashierStaffService $staff,
        private readonly SaleReceiptService $receipts,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request, 'sell');
        $status = $request->validate(['status' => ['nullable', 'in:open,done']])['status'] ?? 'open';

        return response()->json(['data' => ['open' => $this->bulk->open($ctx->store), 'orders' => $this->bulk->list($ctx->store, $status),
            'methods' => collect(CashierBulkService::PAY_METHODS)->map(fn ($l, $k) => ['key' => $k, 'label' => $l])->values()]]);
    }

    public function store(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request, 'sell');
        abort_unless($this->bulk->open($ctx->store), 403, 'طلبات الكميات ما انفتحت لمحلك لسه.');
        $data = $request->validate([
            'customer_name' => ['required', 'string', 'min:2', 'max:120'],
            'customer_phone' => ['required', 'string', 'max:20'],
            'items' => ['required', 'array', 'min:1', 'max:60'],
            'items.*.product_id' => ['nullable', 'integer'],
            'items.*.name' => ['required_without:items.*.product_id', 'nullable', 'string', 'max:120'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0', 'max:100000', 'decimal:0,2'],
            'deliver_at' => ['required', 'date', 'after:'.now()->subHour()->toIso8601String()],
            'note' => ['nullable', 'string', 'max:300'],
            'vat' => ['sometimes', 'boolean'],
            'deposit' => ['nullable', 'numeric', 'gt:0', 'max:1000000', 'decimal:0,2'],
            'method' => ['required_with:deposit', 'nullable', Rule::in(array_keys(CashierBulkService::PAY_METHODS))],
        ], ['deliver_at.after' => 'موعد التسليم لازم يكون بعد الآن.']);
        $actor = $this->actor($ctx);
        $order = \Illuminate\Support\Facades\DB::transaction(function () use ($ctx, $data, $actor): CashierBulkOrder {
            $order = $this->bulk->create($ctx->store, $data, $actor);
            if (! empty($data['deposit'])) {
                $this->bulk->pay($order, (float) $data['deposit'], $data['method'], $actor);
            }

            return $order;
        });

        return response()->json(['message' => 'تم تسجيل الطلب.', 'data' => $this->bulk->payload($order->fresh())], 201);
    }

    public function pay(Request $request, CashierBulkOrder $order): JsonResponse
    {
        $ctx = $this->ctx($request, 'sell', $order);
        $data = $request->validate(['amount' => ['required', 'numeric', 'gt:0', 'max:1000000', 'decimal:0,2'],
            'method' => ['required', Rule::in(array_keys(CashierBulkService::PAY_METHODS))]]);
        $this->bulk->pay($order, (float) $data['amount'], $data['method'], $this->actor($ctx));

        return response()->json(['message' => 'تم تسجيل الدفعة.', 'data' => $this->bulk->payload($order->fresh())], 201);
    }

    public function deliver(Request $request, CashierBulkOrder $order): JsonResponse
    {
        $ctx = $this->ctx($request, 'sell', $order);
        $method = $request->validate(['method' => ['nullable', Rule::in(array_keys(CashierBulkService::PAY_METHODS))]])['method'] ?? null;
        $receipt = $this->bulk->deliver($ctx->store, $order, $method, $this->actor($ctx));

        return response()->json(['message' => 'تم التسليم وطلعت الفاتورة.', 'data' => $this->bulk->payload($order->fresh()), 'receipt' => $this->receipts->payload($receipt)]);
    }

    public function cancel(Request $request, CashierBulkOrder $order): JsonResponse
    {
        $ctx = $this->ctx($request, 'refund', $order);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:200'], 'refund' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'method' => ['required', Rule::in(array_keys(CashierBulkService::PAY_METHODS))]], ['reason.required' => 'اكتب سبب الإلغاء.']);
        $this->bulk->cancel($order, $data['reason'], (float) $data['refund'], $data['method'], $this->actor($ctx));

        return response()->json(['message' => 'تم إلغاء الطلب.', 'data' => $this->bulk->payload($order->fresh())]);
    }

    private function ctx(Request $request, string $permission, ?CashierBulkOrder $order = null): CashierContext
    {
        $ctx = $this->staff->resolve($request);
        abort_if($order !== null && $order->store_id !== $ctx->store->id, 404);
        abort_unless($ctx->can($permission), 403, 'ما عندك صلاحية.');
        abort_unless($this->bulk->usable($ctx->store), 403, 'طلبات الكميات ما انفتحت لمحلك لسه.');

        return $ctx;
    }

    private function actor(CashierContext $ctx): array
    {
        $shift = $this->staff->openShift($ctx);
        abort_if($shift === null && ! $ctx->isOwner(), 422, 'افتح الوردية أول.');

        return ['staff_id' => $ctx->staff?->id, 'staff_name' => $ctx->staff?->name, 'shift_id' => $shift?->id];
    }
}
