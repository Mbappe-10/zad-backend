<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Services\App\CashierBillService;
use App\Services\App\CashierContext;
use App\Services\App\CashierStaffService;
use App\Services\App\CashierZadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/** «فواتير المشتريات والمصروفات»: the owner or an employee with the «bills» permission photographs them; the owner decides. */
class CashierBillController extends Controller
{
    public function __construct(
        private readonly CashierBillService $bills,
        private readonly CashierStaffService $staff,
        private readonly CashierZadService $cashier,
    ) {}

    public function index(Request $request): JsonResponse
    {
        [$ctx, $store] = $this->ctx($request);
        $month = (string) $request->query('month', now(CashierBillService::TZ)->format('Y-m'));
        abort_unless(preg_match('/^\d{4}-\d{2}$/', $month) === 1, 422, 'الشهر غير صحيح.');

        return response()->json(['data' => $this->bills->overview($store, $month, $ctx)]);
    }

    public function store(Request $request): JsonResponse
    {
        [$ctx, $store] = $this->ctx($request);
        $cats = array_keys(CashierBillService::PURCHASE_CATEGORIES + CashierBillService::EXPENSE_CATEGORIES);
        $d = $request->validate([
            'kind' => ['required', 'in:purchase,expense'],
            'category' => ['required', Rule::in($cats)],
            'supplier_name' => ['nullable', 'string', 'max:150'],
            'supplier_vat' => ['nullable', 'string', 'max:20'],
            'invoice_number' => ['nullable', 'string', 'max:60'],
            'invoice_at' => ['required', 'date'],
            'total' => ['required', 'numeric', 'gt:0', 'max:10000000'],
            'vat_amount' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'method' => ['nullable', 'in:cash,card,transfer'],
            'note' => ['nullable', 'string', 'max:200'],
            'qr' => ['nullable', 'string', 'max:2000'],
            'via' => ['nullable', 'in:camera,gallery'],
            'photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
        ], ['photo.required' => 'صوّر الفاتورة. ما تنحفظ بدون صورتها.']);
        $bill = $this->bills->record($store, $ctx, $d, $request->file('photo'), $this->actor($request, $ctx));

        return response()->json([
            'message' => $bill['status'] === 'approved' ? 'انحفظت الفاتورة.' : 'انحفظت الفاتورة وتنتظر اعتماد صاحب المحل.',
            'data' => $bill,
        ], 201);
    }

    public function decide(Request $request, int $bill): JsonResponse
    {
        [$ctx, $store] = $this->ctx($request, true);
        $d = $request->validate(['action' => ['required', 'in:approve,reject'], 'reason' => ['nullable', 'string', 'max:200']]);

        return response()->json(['data' => $this->bills->decide($store, $bill, $d['action'], $d['reason'] ?? null, $this->actor($request, $ctx))]);
    }

    public function photo(Request $request, int $bill)
    {
        [, $store] = $this->ctx($request);
        [$disk, $path] = $this->bills->photo($store, $bill);
        $bytes = Storage::disk($disk)->get($path);
        abort_if($bytes === null, 404);
        $mime = str_ends_with($path, '.png') ? 'image/png' : (str_ends_with($path, '.webp') ? 'image/webp' : 'image/jpeg');

        return response($bytes, 200, ['Content-Type' => $mime, 'Cache-Control' => 'private, max-age=600']);
    }

    public function settings(Request $request): JsonResponse
    {
        [$ctx, $store] = $this->ctx($request, true);
        $d = $request->validate(['allow_gallery' => ['required', 'boolean']]);
        $store->forceFill(['bills_allow_gallery' => (bool) $d['allow_gallery']])->save();

        return response()->json(['data' => $this->bills->overview($store, now(CashierBillService::TZ)->format('Y-m'), $ctx)]);
    }

    /** @return array{0: CashierContext, 1: Store} */
    private function ctx(Request $request, bool $ownerOnly = false): array
    {
        abort_unless($this->bills->ready(), 503, 'الميزة قيد التجهيز، جرّب بعد دقائق.');
        $ctx = $this->staff->resolve($request);
        abort_unless($ownerOnly ? $ctx->isOwner() : $ctx->can('bills'), 403, $ownerOnly ? 'هذا لصاحب المحل فقط.' : 'ما عندك صلاحية المشتريات.');
        abort_unless(($this->cashier->entitlement($ctx->store->productiveFamily)['tier'] ?? null) === 'pro', 403, 'هذي الميزة ضمن كاشير زاد برو.');

        return [$ctx, $ctx->store];
    }

    private function actor(Request $request, CashierContext $ctx): string
    {
        return (string) ($ctx->staff?->name ?: $request->user()?->name ?: 'صاحب المحل');
    }
}
