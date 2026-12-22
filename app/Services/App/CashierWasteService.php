<?php

namespace App\Services\App;

use App\Models\CashierProduction;
use App\Models\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Batch waste: the owner's tolerance and the monthly report (owner only). */
class CashierWasteService
{
    public const DEFAULT_TOLERANCE = 3.0;

    public function ready(): bool
    {
        return Schema::hasColumn('cashier_productions', 'waste_quantity') && Schema::hasTable('cashier_waste_settings');
    }

    public function tolerance(Store $store): float
    {
        $value = DB::table('cashier_waste_settings')->where('store_id', $store->id)->value('tolerance_percent');

        return $value === null ? self::DEFAULT_TOLERANCE : (float) $value;
    }

    public function setTolerance(Store $store, float $percent): void
    {
        DB::table('cashier_waste_settings')->updateOrInsert(['store_id' => $store->id],
            ['tolerance_percent' => round($percent, 2), 'updated_at' => now()]);
    }

    /** Cost of the wasted part of the batches recorded between two moments. */
    public function cost(Store $store, Carbon $from, Carbon $to): float
    {
        return $this->ready()
            ? round((float) CashierProduction::query()->where('store_id', $store->id)->whereBetween('created_at', [$from, $to])->sum('waste_cost'), 2)
            : 0.0;
    }

    public function report(Store $store, string $month): array
    {
        $start = Carbon::createFromFormat('Y-m-d', $month.'-01', CashierGrowthService::TZ)->startOfDay();
        $rows = CashierProduction::query()->where('store_id', $store->id)
            ->whereBetween('created_at', [$start->copy()->utc(), $start->copy()->endOfMonth()->utc()])
            ->latest('id')->get();
        $names = DB::table('products')->whereIn('id', $rows->pluck('product_id')->unique())->pluck('name_ar', 'id');
        $expected = (int) $rows->sum(fn ($r) => $r->planned_quantity ?? $r->quantity);

        return [
            'month' => $month,
            'tolerance_percent' => $this->tolerance($store),
            'batches' => $rows->count(),
            'expected_quantity' => $expected,
            'waste_quantity' => (int) $rows->sum('waste_quantity'),
            'waste_percent' => $expected > 0 ? round((int) $rows->sum('waste_quantity') / $expected * 100, 1) : 0,
            'waste_cost' => round((float) $rows->sum('waste_cost'), 2),
            'by_staff' => $rows->groupBy(fn ($r) => $r->staff_name ?: 'المالك')->map(fn ($group, $name) => [
                'name' => $name,
                'batches' => $group->count(),
                'waste_quantity' => (int) $group->sum('waste_quantity'),
                'waste_cost' => round((float) $group->sum('waste_cost'), 2),
                'over_tolerance' => $group->where('over_tolerance', true)->count(),
            ])->sortByDesc('waste_cost')->values()->all(),
            'flagged' => $rows->where('over_tolerance', true)->take(30)->map(fn ($r) => [
                'id' => $r->id,
                'product' => $names[$r->product_id] ?? '—',
                'staff_name' => $r->staff_name ?: 'المالك',
                'expected' => (int) $r->planned_quantity,
                'made' => (int) $r->quantity,
                'waste_quantity' => (int) $r->waste_quantity,
                'waste_cost' => (float) $r->waste_cost,
                'at' => $r->created_at?->toISOString(),
            ])->values()->all(),
        ];
    }
}
