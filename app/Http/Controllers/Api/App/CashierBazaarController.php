<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\CashierBazaar;
use App\Services\App\CashierBazaarService;
use App\Services\App\CashierContext;
use App\Services\App\CashierStaffService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** «وضع المعارض»: whoever sells sees the open fair; its money is for «التقارير» only. */
class CashierBazaarController extends Controller
{
    public function __construct(private readonly CashierBazaarService $bazaars, private readonly CashierStaffService $staff) {}

    public function index(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request, 'sell');
        $current = $this->bazaars->current($ctx->store);
        $reports = $ctx->can('reports');

        return response()->json(['data' => [
            'open' => $this->bazaars->open($ctx->store),
            'reports' => $reports,
            'current' => $current ? ($reports ? $this->bazaars->report($current) : $this->bazaars->brief($current)) : null,
            'past' => $reports ? CashierBazaar::query()->where('store_id', $ctx->store->id)->whereNotNull('closed_at')->latest('closed_at')->limit(30)->get()
                ->map(fn (CashierBazaar $b): array => $this->bazaars->brief($b)) : [],
            'cost_kinds' => collect(CashierBazaarService::COSTS)->map(fn ($l, $k) => ['key' => $k, 'label' => $l])->values(),
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request, 'reports');
        abort_unless($this->bazaars->open($ctx->store), 403, 'وضع المعارض ما انفتح لمحلك لسه.');
        $data = $request->validate(['name' => ['required', 'string', 'min:2', 'max:120']], ['name.required' => 'اكتب اسم المعرض.']);
        $bazaar = $this->bazaars->start($ctx->store, $data['name']);

        return response()->json(['message' => 'انفتح المعرض.', 'data' => $this->bazaars->report($bazaar)], 201);
    }

    public function show(Request $request, CashierBazaar $bazaar): JsonResponse
    {
        $this->ctx($request, 'reports', $bazaar);

        return response()->json(['data' => $this->bazaars->report($bazaar)]);
    }

    /** A cost of the fair is a normal expense of the shop too, so the accountant's file has it. */
    public function cost(Request $request, CashierBazaar $bazaar): JsonResponse
    {
        $ctx = $this->ctx($request, 'reports', $bazaar);
        $data = $request->validate([
            'category' => ['required', Rule::in(array_keys(CashierBazaarService::COSTS))],
            'amount' => ['required', 'numeric', 'gt:0', 'max:1000000', 'decimal:0,2'],
            'note' => ['nullable', 'string', 'max:120'],
        ]);
        DB::table('cashier_expenses')->insert(['store_id' => $ctx->store->id, 'bazaar_id' => $bazaar->id, 'category' => $data['category'],
            'amount' => $data['amount'], 'spent_on' => now('Asia/Riyadh')->toDateString(), 'method' => 'cash',
            'note' => mb_substr('معرض '.$bazaar->name.(($data['note'] ?? '') !== '' ? ': '.$data['note'] : ''), 0, 200),
            'created_by' => $request->user()?->id, 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['message' => 'تم تسجيل التكلفة.', 'data' => $this->bazaars->report($bazaar)], 201);
    }

    public function close(Request $request, CashierBazaar $bazaar): JsonResponse
    {
        $this->ctx($request, 'reports', $bazaar);
        if ($bazaar->closed_at === null) {
            $bazaar->update(['closed_at' => now()]);
        }

        return response()->json(['message' => 'تم إقفال المعرض.', 'data' => $this->bazaars->report($bazaar)]);
    }

    private function ctx(Request $request, string $permission, ?CashierBazaar $bazaar = null): CashierContext
    {
        $ctx = $this->staff->resolve($request);
        abort_if($bazaar !== null && $bazaar->store_id !== $ctx->store->id, 404);
        abort_unless($ctx->can($permission), 403, 'ما عندك صلاحية.');
        abort_unless($this->bazaars->usable($ctx->store), 403, 'وضع المعارض ما انفتح لمحلك لسه.');

        return $ctx;
    }
}
