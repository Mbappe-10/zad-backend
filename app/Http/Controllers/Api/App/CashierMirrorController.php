<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Services\App\CashierMirrorService;
use App\Services\App\CashierStaffService;
use App\Services\App\CashierZadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** «شاشتك في جوالك» for the cashier: the counters' stickers and the live cart. */
class CashierMirrorController extends Controller
{
    public function __construct(
        private readonly CashierMirrorService $mirror,
        private readonly CashierStaffService $staff,
        private readonly CashierZadService $cashier,
    ) {}

    private function store(Request $request, bool $ownerOnly = false): Store
    {
        abort_unless($this->mirror->ready(), 503, 'الميزة قيد التجهيز، جرّب بعد دقائق.');
        $ctx = $this->staff->resolve($request);
        abort_if($ownerOnly && ! $ctx->isOwner(), 403, 'هذا للمالك فقط.');
        abort_unless(($this->cashier->entitlement($ctx->store->productiveFamily)['tier'] ?? null) === 'pro', 403, 'هذي الميزة ضمن كاشير زاد برو.');

        return $ctx->store;
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => [
            'stations' => $this->mirror->stations($this->store($request)),
            'max' => CashierMirrorService::MAX_STATIONS,
        ]]);
    }

    public function create(Request $request): JsonResponse
    {
        $store = $this->store($request, true);
        $name = $request->validate(['name' => ['required', 'string', 'min:1', 'max:40']])['name'];

        return response()->json(['message' => 'تم إضافة الملصق.', 'data' => $this->mirror->create($store, $name)], 201);
    }

    public function update(Request $request, int $station): JsonResponse
    {
        $store = $this->store($request, true);
        $name = $request->validate(['name' => ['required', 'string', 'min:1', 'max:40']])['name'];

        return response()->json(['data' => $this->mirror->rename($store, $station, $name)]);
    }

    public function destroy(Request $request, int $station): JsonResponse
    {
        $this->mirror->retire($this->store($request, true), $station);

        return response()->json(['message' => 'تم إيقاف الملصق، والباركود حقه ما عاد يشتغل.']);
    }

    /** The A4 sheet of four stickers for this counter, to print at any print shop. */
    public function sticker(Request $request, int $station): Response
    {
        $store = $this->store($request, true);
        $pdf = $this->mirror->stickerPdf($store, $this->mirror->station($store, $station));

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="zad-sticker-'.$station.'.pdf"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** The cart as the cashier sees it: shows on the customer's phone at this counter. */
    public function cart(Request $request, int $station): JsonResponse
    {
        $store = $this->store($request);
        $data = $request->validate([
            'items' => ['present', 'array', 'max:80'],
            'items.*.name' => ['required', 'string', 'max:120'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:999'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0', 'max:100000'],
            'items.*.base_price' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'items.*.image_url' => ['nullable', 'string', 'max:600'],
            'discount' => ['nullable', 'numeric', 'min:0'],
        ]);

        return response()->json(['data' => $this->mirror->pushCart($store, $station, $data['items'], (float) ($data['discount'] ?? 0))]);
    }
}
