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
        if (array_key_exists('default_rate', $data)) {
            $partner->update(['families_commission_rate' => round((float) $data['default_rate'], 2)]);
        }
        foreach ($data['products'] ?? [] as $row) {
            PartnerFamilyProduct::query()->whereKey($row['id'])->where('partner_account_id', $partner->id)
                ->update(['commission_rate' => $row['rate'] === null ? null : round((float) $row['rate'], 2)]);
        }

        return response()->json(['data' => $this->finance->economics($partner->fresh()), 'message' => 'تم حفظ النسب. تنطبق على المبيعات الجاية.']);
    }

    private function partner(Request $request): PartnerAccount
    {
        $partner = $this->partners->forUser($request->user());
        abort_unless($partner !== null, 403, 'هذه الصفحة لحسابات الشركاء فقط.');
        abort_if($partner->status === 'suspended', 403, 'حساب الشريك موقوف من إدارة زاد سينك.');

        return $partner;
    }
}
