<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\PartnerAccount;
use App\Models\PartnerFamily;
use App\Models\PartnerFamilyProduct;
use App\Services\App\CashierGrowthService;
use App\Services\Partners\PartnerAccountService;
use App\Services\Partners\PartnerFinanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The partner's own net profit, expenses and shelf waste. Owner only. Nothing here changes a family's
 * statement or settlement: the family's share of spoiled goods is recorded for both sides to agree on.
 */
class PartnerProfitController extends Controller
{
    public const DEFAULT_FAMILY_SHARE = 10.0;

    public function __construct(private PartnerAccountService $partners, private PartnerFinanceService $finance) {}

    public function show(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        $month = $this->month($request);
        $start = Carbon::createFromFormat('Y-m-d H:i:s', $month.'-01 00:00:00', CashierGrowthService::TZ);
        $end = $start->copy()->endOfMonth();
        $totals = $this->finance->summary($partner, $start->copy()->utc(), $end->copy()->utc(), [], false)['totals'];
        $expenses = DB::table('partner_expenses')->where('partner_account_id', $partner->id)->whereNull('deleted_at')
            ->whereBetween('spent_on', [$start->toDateString(), $end->toDateString()])->orderByDesc('spent_on')->orderByDesc('id')->get();
        $waste = DB::table('partner_shelf_waste')->where('partner_account_id', $partner->id)
            ->whereBetween('created_at', [$start->copy()->utc(), $end->copy()->utc()])->orderByDesc('id')->get();
        $share = round((float) $totals['commission'], 2);
        $zad = round((float) $totals['zad_commission'], 2);
        $spent = round((float) $expenses->sum('amount'), 2);
        $wasted = round((float) $waste->sum('partner_amount'), 2);

        return response()->json(['data' => [
            'month' => $month,
            'sales' => $totals['sales'],
            'partner_share' => $share,
            'zad_commission' => $zad,
            'expenses' => $spent,
            'waste' => $wasted,
            'family_waste' => round((float) $waste->sum('family_amount'), 2),
            'net_profit' => round($share - $zad - $spent - $wasted, 2),
            'categories' => CashierGrowthService::EXPENSE_CATEGORIES,
            'expense_items' => $expenses->map(fn ($e) => [
                'id' => (int) $e->id, 'label' => CashierGrowthService::EXPENSE_CATEGORIES[$e->category] ?? $e->category,
                'amount' => (float) $e->amount, 'spent_on' => substr((string) $e->spent_on, 0, 10), 'note' => $e->note,
            ])->values(),
            'waste_items' => $waste->map(fn ($w) => [
                'name' => $w->name, 'quantity' => (int) $w->quantity, 'value' => (float) $w->value,
                'family_amount' => (float) $w->family_amount, 'partner_amount' => (float) $w->partner_amount,
                'reason' => $w->reason, 'at' => Carbon::parse($w->created_at, 'UTC')->toIso8601String(),
            ])->values(),
            'products' => PartnerFamilyProduct::query()->where('partner_account_id', $partner->id)->where('stock', '>', 0)
                ->orderBy('name')->get(['id', 'name', 'stock', 'partner_family_id'])
                ->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'stock' => (int) $p->stock])->values(),
            'families' => PartnerFamily::query()->where('partner_account_id', $partner->id)->where('status', 'active')
                ->orderBy('store_name')->get(['id', 'store_name', 'waste_share_percent'])
                ->map(fn ($f) => ['id' => $f->id, 'name' => $f->store_name,
                    'share' => $f->waste_share_percent === null ? self::DEFAULT_FAMILY_SHARE : (float) $f->waste_share_percent])->values(),
        ]]);
    }

    public function storeExpense(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        $data = $request->validate([
            'category' => ['required', 'in:'.implode(',', array_keys(CashierGrowthService::EXPENSE_CATEGORIES))],
            'amount' => ['required', 'numeric', 'gt:0', 'max:10000000'],
            'spent_on' => ['required', 'date', 'before_or_equal:'.now(CashierGrowthService::TZ)->addDay()->toDateString()],
            'note' => ['nullable', 'string', 'max:200'],
        ]);
        $id = DB::table('partner_expenses')->insertGetId($data + [
            'partner_account_id' => $partner->id, 'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return response()->json(['message' => 'تم تسجيل المصروف.', 'data' => ['id' => $id]], 201);
    }

    /** Hidden, never removed: financial records stay. */
    public function deleteExpense(Request $request, int $expense): JsonResponse
    {
        $partner = $this->partner($request);
        $done = DB::table('partner_expenses')->where('partner_account_id', $partner->id)->where('id', $expense)
            ->whereNull('deleted_at')->update(['deleted_at' => now(), 'updated_at' => now()]);
        abort_unless($done > 0, 404);

        return response()->json(['message' => 'تم حذف المصروف.']);
    }

    public function storeWaste(Request $request): JsonResponse
    {
        $partner = $this->partner($request);
        $data = $request->validate([
            'product_id' => ['required', 'integer'],
            'quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'reason' => ['nullable', 'string', 'max:200'],
        ]);
        $row = DB::transaction(function () use ($partner, $data, $request): array {
            $product = PartnerFamilyProduct::query()->where('partner_account_id', $partner->id)->lockForUpdate()->findOrFail($data['product_id']);
            abort_if($data['quantity'] > (int) $product->stock, 422, 'الكمية أكبر من الموجود على الرف ('.(int) $product->stock.').');
            $family = PartnerFamily::query()->findOrFail($product->partner_family_id);
            $percent = $family->waste_share_percent === null ? self::DEFAULT_FAMILY_SHARE : (float) $family->waste_share_percent;
            // Valued at what the family would have received for it: the partner's own share is not a loss to repay.
            $rate = $product->commission_rate !== null ? (float) $product->commission_rate : (float) ($partner->families_commission_rate ?? 20);
            $unit = round((float) $product->price * (100 - $rate) / 100, 2);
            $value = round($unit * $data['quantity'], 2);
            $familyAmount = round($value * $percent / 100, 2);
            $row = [
                'partner_account_id' => $partner->id, 'partner_family_id' => $family->id, 'partner_family_product_id' => $product->id,
                'name' => $product->name, 'quantity' => $data['quantity'], 'value' => $value, 'family_percent' => $percent,
                'family_amount' => $familyAmount, 'partner_amount' => round($value - $familyAmount, 2),
                'reason' => $data['reason'] ?? null, 'recorded_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
            ];
            DB::table('partner_shelf_waste')->insert($row);
            $product->decrement('stock', $data['quantity']);

            return $row;
        });

        return response()->json(['message' => 'تم تسجيل التالف وخصمه من الرف.', 'data' => [
            'value' => $row['value'], 'family_amount' => $row['family_amount'], 'partner_amount' => $row['partner_amount'],
        ]], 201);
    }

    public function familyShare(Request $request, int $family): JsonResponse
    {
        $partner = $this->partner($request);
        $data = $request->validate(['percent' => ['required', 'numeric', 'min:0', 'max:100']]);
        $row = PartnerFamily::query()->where('partner_account_id', $partner->id)->findOrFail($family);
        DB::table('partner_families')->where('id', $row->id)->update(['waste_share_percent' => $data['percent'], 'updated_at' => now()]);

        return response()->json(['message' => 'تم حفظ نسبة الأسرة من التالف.']);
    }

    private function month(Request $request): string
    {
        $month = (string) $request->query('month', '');

        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1 ? $month : now(CashierGrowthService::TZ)->format('Y-m');
    }

    private function partner(Request $request): PartnerAccount
    {
        $partner = $this->partners->forUser($request->user());
        abort_unless($partner !== null, 403, 'هذه الصفحة لمالك حساب الشريك فقط.');
        abort_if($partner->status === 'suspended', 403, 'حساب الشريك موقوف من إدارة زاد سينك.');
        abort_unless(Schema::hasTable('partner_shelf_waste'), 503, 'هذه الميزة لم تُفعّل بعد.');

        return $partner;
    }
}
