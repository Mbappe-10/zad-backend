<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\SaleReceipt;
use App\Services\App\CashierStaffService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * «اقترح على العميل» on the sell screen: products this store's customers often buy together
 * (last 30 days of its own paid receipts). Only product names and how often — no money, no customers —
 * so any cashier (owner, staff or a shop device) may read it. The store comes from the cashier context.
 */
final class CashierSuggestController extends Controller
{
    public function __construct(private readonly CashierStaffService $staff) {}

    public function __invoke(Request $request): JsonResponse
    {
        $store = $this->staff->resolve($request)->store;
        $pairs = Cache::remember('cashier_pairs:'.$store->id, now()->addMinutes(30), fn () => self::pairs((int) $store->id));

        return response()->json(['data' => ['pairs' => $pairs]]);
    }

    /** @return list<array{a:string,b:string,n:int,pct:int}> «b» is often bought with «a». */
    public static function pairs(int $storeId): array
    {
        $receipts = SaleReceipt::query()->where('store_id', $storeId)->where('status', 'paid')
            ->where('issued_at', '>=', now()->subDays(30))->latest('issued_at')->limit(3000)->get(['items']);
        $single = [];
        $pair = [];
        foreach ($receipts as $r) {
            $names = [];
            foreach (array_slice((array) $r->items, 0, 30) as $i) {
                $n = trim((string) ($i['name'] ?? ''));
                if ($n !== '') {
                    $names[$n] = true;
                }
            }
            $names = array_keys($names);
            foreach ($names as $n) {
                $single[$n] = ($single[$n] ?? 0) + 1;
            }
            foreach ($names as $x) {
                foreach ($names as $y) {
                    if ($x !== $y) {
                        $pair[$x."\n".$y] = ($pair[$x."\n".$y] ?? 0) + 1;
                    }
                }
            }
        }
        arsort($pair);
        $rows = [];
        foreach ($pair as $k => $c) {
            if ($c < 2 || count($rows) >= 40) {
                break;
            }
            [$a, $b] = explode("\n", $k);
            $rows[] = ['a' => $a, 'b' => $b, 'n' => $c, 'pct' => (int) round($c / max(1, $single[$a] ?? 1) * 100)];
        }

        return $rows;
    }
}
