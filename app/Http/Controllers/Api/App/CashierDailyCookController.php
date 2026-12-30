<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\CashierDailyCook;
use App\Models\Product;
use App\Services\App\CashierContext;
use App\Services\App\CashierDailyCookService;
use App\Services\App\CashierStaffService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** «طبخة اليوم»: anyone who sells sees what is left; the owner and «المخزون» employees write what was made. */
class CashierDailyCookController extends Controller
{
    public function __construct(private readonly CashierDailyCookService $cooks, private readonly CashierStaffService $staff) {}

    public function index(Request $request): JsonResponse
    {
        $ctx = $this->staff->resolve($request);
        abort_unless($ctx->can('sell') || $ctx->can('inventory'), 403, 'ما عندك صلاحية.');
        abort_unless($this->cooks->open($ctx->store), 403, 'طبخة اليوم ما انفتحت لمحلك لسه.');

        return $this->board($ctx);
    }

    public function store(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $data = $request->validate([
            'product_id' => ['required', 'integer'],
            'quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'keep_leftover' => ['sometimes', 'boolean'],
        ]);
        $product = $this->product($ctx, (int) $data['product_id']);
        $this->cooks->cook($ctx->store, $product, (int) $data['quantity'], (bool) ($data['keep_leftover'] ?? false), $ctx->staff?->name);

        return $this->board($ctx, 201);
    }

    public function update(Request $request, CashierDailyCook $cook): JsonResponse
    {
        $ctx = $this->ctx($request);
        abort_unless($cook->store_id === $ctx->store->id, 404);
        $this->cooks->correct($cook, (int) $request->validate(['cooked' => ['required', 'integer', 'min:0', 'max:1000000']])['cooked']);

        return $this->board($ctx);
    }

    public function close(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $this->cooks->close($ctx->store, (bool) $request->validate(['keep_leftover' => ['required', 'boolean']])['keep_leftover']);

        return $this->board($ctx);
    }

    public function release(Request $request, int $product): JsonResponse
    {
        $ctx = $this->ctx($request);
        $this->cooks->release($ctx->store, $this->product($ctx, $product));

        return $this->board($ctx);
    }

    private function board(CashierContext $ctx, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->cooks->board($ctx->store) + ['can_write' => $ctx->can('inventory')]], $status);
    }

    private function product(CashierContext $ctx, int $id): Product
    {
        $product = Product::query()->where('store_id', $ctx->store->id)->whereNull('deleted_at')->find($id);
        abort_unless($product, 422, 'منتج غير موجود في متجرك.');

        return $product;
    }

    private function ctx(Request $request): CashierContext
    {
        $ctx = $this->staff->resolve($request);
        abort_unless($ctx->can('inventory'), 403, 'كمية الطبخة يكتبها المالك أو موظف عنده صلاحية المخزون.');
        abort_unless($this->cooks->open($ctx->store), 403, 'طبخة اليوم ما انفتحت لمحلك لسه.');

        return $ctx;
    }
}
