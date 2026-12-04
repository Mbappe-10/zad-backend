<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\PartnerAccount;
use App\Models\PartnerFamilyProduct;
use App\Models\PartnerSettlement;
use App\Services\Partners\PartnerAccountService;
use App\Services\Partners\PartnerFinanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Partner «المالية والمحاسبة»: sales by product, its share, families' dues, paying them, product economics, stock report. */
class PartnerFinanceController extends Controller
{
    public function __construct(
        private readonly PartnerAccountService $partners,
        private readonly PartnerFinanceService $finance,
    ) {}

    /** @return array{0: ?Carbon, 1: ?Carbon, 2: array<int, int>} */
    private function filters(Request $request): array
    {
        $data = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'family_ids' => ['nullable', 'array', 'max:500'],
            'family_ids.*' => ['integer'],
        ], ['to.after_or_equal' => 'تاريخ النهاية لازم يكون بعد البداية.']);

        return [
            isset($data['from']) ? Carbon::parse($data['from'], 'Asia/Riyadh')->startOfDay()->utc() : null,
            isset($data['to']) ? Carbon::parse($data['to'], 'Asia/Riyadh')->endOfDay()->utc() : null,
            array_map('intval', $data['family_ids'] ?? []),
        ];
    }

    public function summary(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        [$from, $to, $families] = $this->filters($request);

        return response()->json(['data' => $this->finance->summary($partner, $from, $to, $families, $request->boolean('unpaid'))
            + ['default_rate' => (float) $partner->families_commission_rate]]);
    }

    public function detail(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        [$from, $to, $families] = $this->filters($request);

        return response()->json(['data' => $this->finance->detail($partner, $from, $to, $families)->values()]);
    }

    public function settle(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        [$from, $to, $families] = $this->filters($request);
        $note = $request->validate(['note' => ['nullable', 'string', 'max:300']])['note'] ?? null;
        $s = $this->finance->settle($partner, $from, $to, $families, $note, $request->user()->id);

        return response()->json(['data' => $this->finance->settlementPayload($s), 'message' => 'تمت التسوية، ومبيعاتها ما تنحسب مرة ثانية.'], 201);
    }

    public function settlements(Request $request): JsonResponse
    {
        $partner = $this->partner($request);

        return response()->json(['data' => PartnerSettlement::query()->where('partner_account_id', $partner->id)->latest('id')
            ->limit(200)->get()->map(fn ($s) => $this->finance->settlementPayload($s))->values()]);
    }

    public function approvePayout(Request $request, int $settlement): JsonResponse
    {
        $partner = $this->partner($request);
        $pin = $request->validate(['pin' => ['nullable', 'string', 'max:12']])['pin'] ?? null;
        $s = app(\App\Services\Partners\PartnerSettlementService::class)->approvePayout($partner, $settlement, $this->actor($request), $pin, $request->ip());

        return response()->json(['data' => $this->finance->settlementPayload($s), 'message' => 'تم اعتماد الصرف.']);
    }

    public function pay(Request $request, int $settlement): JsonResponse
    {
        $partner = $this->partner($request);
        $data = $request->validate([
            'family_id' => ['required', 'integer'],
            'method' => ['required', 'in:cash,bank_transfer'],
            'reference' => ['nullable', 'string', 'max:120'],
            'amount' => ['required', 'numeric', 'min:0'],
            'paid_at' => ['nullable', 'date', 'before_or_equal:now'],
            'proof' => ['nullable', 'string', 'max:4500000'],
            'note' => ['nullable', 'string', 'max:300'],
        ], ['method.in' => 'طريقة الصرف: نقداً أو تحويل بنكي.', 'paid_at.before_or_equal' => 'تاريخ الصرف ما يكون في المستقبل.']);
        app(\App\Services\Partners\PartnerSettlementService::class)->pay($partner, $settlement, (int) $data['family_id'], $data, $this->actor($request), $request->ip());

        return response()->json(['data' => $this->finance->settlementPayload(PartnerSettlement::query()->findOrFail($settlement)), 'message' => 'تم تسجيل الصرف.']);
    }

    public function cancelSettlement(Request $request, int $settlement): JsonResponse
    {
        $partner = $this->partner($request);
        $reason = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300']], ['reason.required' => 'اكتب سبب الإلغاء.'])['reason'];
        $s = app(\App\Services\Partners\PartnerSettlementService::class)->cancel($partner, $settlement, $reason, $this->actor($request), $request->ip());

        return response()->json(['data' => $this->finance->settlementPayload($s), 'message' => 'انلغى الكشف ورجعت مبيعاته غير مسوّاة.']);
    }

    /** One family's statement, payout and signed receipt, with signatures and proof, for the receipt PDF. */
    public function receipt(Request $request, int $settlement, int $family): JsonResponse
    {
        $partner = $this->partner($request);
        $s = PartnerSettlement::query()->whereKey($settlement)->where('partner_account_id', $partner->id)->firstOrFail();
        abort_unless(collect($s->families)->contains('family_id', $family), 404);

        return response()->json(['data' => $this->finance->receiptDocument($s, $family)]);
    }

    public function statementLines(Request $request, int $settlement): JsonResponse
    {
        $partner = $this->partner($request);
        $s = PartnerSettlement::query()->whereKey($settlement)->where('partner_account_id', $partner->id)->firstOrFail();

        return response()->json(['data' => $this->finance->statementLines($s, $request->integer('family_id') ?: null)]);
    }

    public function audits(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        $rows = \App\Models\PartnerFinanceAudit::query()->where('partner_account_id', $partner->id)
            ->when($request->query('action'), fn ($q, $a) => $q->where('action', 'like', $a.'%'))
            ->latest('id')->limit(500)->get();

        return response()->json(['data' => $rows->map(fn ($a) => [
            'id' => $a->id, 'action' => $a->action, 'actor' => $a->actor_name, 'actor_type' => $a->actor_type,
            'ref_type' => $a->ref_type, 'ref_id' => $a->ref_id, 'before' => $a->before, 'after' => $a->after,
            'reason' => $a->reason, 'at' => $a->created_at?->toIso8601String(),
        ])->values()]);
    }

    private function actor(Request $request): array
    {
        return ['type' => 'partner', 'id' => $request->user()->id, 'name' => $request->user()->name];
    }

    public function requests(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->finance->openRequests($this->partner($request))]);
    }

    public function economics(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->finance->economics($this->partner($request))]);
    }

    public function stock(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        [$from, $to] = $this->filters($request);

        return response()->json(['data' => $this->finance->stock($partner, $from, $to)]);
    }

    /** The default share on every family product, and per-product overrides (null = back to the default). */
    public function rates(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        $data = $request->validate([
            'default_rate' => ['sometimes', 'numeric', 'min:0', 'max:90'],
            'products' => ['sometimes', 'array', 'max:500'],
            'products.*.id' => ['required', 'integer'],
            'products.*.rate' => ['nullable', 'numeric', 'min:0', 'max:90'],
        ], ['numeric' => 'النسبة رقم.', 'max' => 'النسبة ما تزيد عن 90%.', 'min' => 'النسبة ما تقل عن صفر.']);
        $actor = ['type' => 'partner', 'id' => $request->user()->id, 'name' => $request->user()->name];
        $audit = app(\App\Services\Partners\PartnerFinanceAuditor::class);
        if (array_key_exists('default_rate', $data)) {
            $before = (float) $partner->families_commission_rate;
            $partner->update(['families_commission_rate' => round((float) $data['default_rate'], 2)]);
            if ($before !== (float) $partner->families_commission_rate) {
                $audit->log($partner->id, 'rate.default_changed', $actor, 'partner_account', $partner->id,
                    ['rate' => $before], ['rate' => (float) $partner->families_commission_rate], null, $request->ip());
            }
        }
        foreach ($data['products'] ?? [] as $row) {
            $product = PartnerFamilyProduct::query()->whereKey($row['id'])->where('partner_account_id', $partner->id)->first();
            if (! $product) {
                continue;
            }
            $before = $product->commission_rate === null ? null : (float) $product->commission_rate;
            $after = $row['rate'] === null ? null : round((float) $row['rate'], 2);
            if ($before !== $after) {
                $product->update(['commission_rate' => $after]);
                $audit->log($partner->id, 'rate.product_changed', $actor, 'partner_family_product', $product->id,
                    ['rate' => $before, 'name' => $product->name], ['rate' => $after], null, $request->ip());
            }
        }

        return response()->json(['data' => $this->finance->economics($partner->fresh()), 'message' => 'تم حفظ النسب. تنطبق على المبيعات الجاية.']);
    }

    /** Reading is open to the partner's accountant and financial reviewer; every change stays with the owner. */
    private function partner(Request $request): PartnerAccount
    {
        $roles = $request->isMethod('GET') ? ['owner', 'accountant', 'auditor'] : ['owner'];

        return app(\App\Services\Partners\PartnerAccess::class)->require($request->user(), $roles)[0];
    }
}
