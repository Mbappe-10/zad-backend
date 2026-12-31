<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\CashierCourierJob;
use App\Services\App\CashierContext;
use App\Services\App\CashierCourierService;
use App\Services\App\CashierStaffService;
use App\Services\App\ShopWalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The shop's wallet and its Zad Sync couriers. Money and the shop's place belong to the owner; whoever sells may ask for a price. */
class CashierCourierController extends Controller
{
    public function __construct(
        private readonly CashierStaffService $staff,
        private readonly CashierCourierService $couriers,
        private readonly ShopWalletService $wallets,
    ) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->page($this->ctx($request))]);
    }

    public function quote(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        abort_unless($this->couriers->open($ctx->store), 403, 'مندوب زاد سينك ما انفتح لمحلك لسه.');
        $d = $request->validate([
            'latitude' => ['required', 'numeric', 'between:16,32.5'], 'longitude' => ['required', 'numeric', 'between:34,56'],
            'size' => ['required', Rule::in(CashierCourierService::SIZES)],
        ]);
        $balance = ShopWalletService::parts($this->wallets->wallet($ctx->store))['total'];

        return response()->json(['data' => $this->couriers->quote($ctx->store, (float) $d['latitude'], (float) $d['longitude'], $d['size'])
            + ['balance' => $balance]]);
    }

    /** Where the courier picks up: the market store's place, or the one a standalone cashier writes once. */
    public function place(Request $request): JsonResponse
    {
        $ctx = $this->owner($request);
        $d = $request->validate([
            'latitude' => ['required', 'numeric', 'between:16,32.5'], 'longitude' => ['required', 'numeric', 'between:34,56'],
            'address' => ['nullable', 'string', 'max:200'],
        ]);
        $ctx->store->forceFill(['pickup_latitude' => $d['latitude'], 'pickup_longitude' => $d['longitude'],
            'pickup_address' => $d['address'] ?? $ctx->store->pickup_address ?? $ctx->store->name_ar])->save();

        return response()->json(['message' => 'تم حفظ موقع محلك.', 'data' => $this->page($ctx)]);
    }

    public function topup(Request $request): JsonResponse
    {
        $ctx = $this->owner($request);
        abort_unless($this->couriers->open($ctx->store), 403, 'المحفظة ما انفتحت لمحلك لسه.');
        $d = $request->validate(['amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2'], 'sender_name' => ['required', 'string', 'min:3', 'max:120']],
            ['sender_name.required' => 'اكتب اسم صاحب الحساب اللي حوّلت منه.']);
        $topup = $this->wallets->requestTopup($ctx->store, (float) $d['amount'], $d['sender_name'], $request->user()?->id);

        return response()->json(['message' => 'سجلنا تحويلك. ينضاف لرصيدك بعد ما نتأكد من وصوله.', 'topup' => $this->wallets->topupRow($topup), 'data' => $this->page($ctx)], 201);
    }

    public function release(Request $request, CashierCourierJob $job): JsonResponse
    {
        $ctx = $this->ctx($request, $job);
        $this->couriers->release($job, $request->user()?->id);

        return response()->json(['message' => 'انعرض الطلب على المناديب.', 'data' => $this->page($ctx)]);
    }

    public function cancel(Request $request, CashierCourierJob $job): JsonResponse
    {
        $ctx = $this->ctx($request, $job);
        $this->couriers->cancel($job, $request->user()?->id);

        return response()->json(['message' => 'تم الإلغاء، ورجع المبلغ لمحفظتك.', 'data' => $this->page($ctx)]);
    }

    private function page(CashierContext $ctx): array
    {
        $store = $ctx->store->refresh();

        return ['open' => $this->couriers->open($store), 'owner' => $ctx->isOwner(),
            'place' => $store->pickup_latitude !== null && $store->pickup_longitude !== null
                ? ['latitude' => (float) $store->pickup_latitude, 'longitude' => (float) $store->pickup_longitude, 'address' => $store->pickup_address] : null,
            'wallet' => $ctx->isOwner() ? $this->wallets->summary($store) : null,
            'jobs' => $this->couriers->jobs($store)];
    }

    private function ctx(Request $request, ?CashierCourierJob $job = null): CashierContext
    {
        $ctx = $this->staff->resolve($request);
        abort_if($job !== null && $job->store_id !== $ctx->store->id, 404);
        abort_unless($ctx->can('sell'), 403, 'ما عندك صلاحية البيع.');
        abort_unless($this->couriers->usable($ctx->store), 403, 'مندوب زاد سينك ما انفتح لمحلك لسه.');

        return $ctx;
    }

    private function owner(Request $request): CashierContext
    {
        $ctx = $this->ctx($request);
        abort_unless($ctx->isOwner(), 403, 'هذي لصاحب المحل.');

        return $ctx;
    }
}
