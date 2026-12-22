<?php

namespace App\Http\Middleware;

use App\Models\PartnerSale;
use App\Models\SaleReceipt;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

/**
 * The same checkout sent twice (lost reply, retry) issues one invoice only.
 * Requests without X-Sale-Key (older app builds) pass through unchanged.
 */
class DedupeCashierSale
{
    public const WRITTEN = 'zad_sale_written';

    private const TABLE = 'cashier_sale_requests';

    public function handle(Request $request, Closure $next): Response
    {
        $key = (string) $request->header('X-Sale-Key', '');
        if (! preg_match('/^[A-Za-z0-9-]{16,64}$/', $key) || ! Schema::hasTable(self::TABLE)) {
            return $next($request);
        }

        $scope = self::scope($request);
        $row = DB::table(self::TABLE)->where('scope', $scope)->where('sale_key', $key);
        $claimed = DB::table(self::TABLE)->insertOrIgnore(['scope' => $scope, 'sale_key' => $key, 'created_at' => now()]) === 1;

        if (! $claimed) {
            $first = (clone $row)->first();
            if ($first && $first->response !== null) {
                return $this->mark(response($first->response, (int) $first->status, ['Content-Type' => 'application/json']));
            }

            return $this->mark(response()->json([
                'message' => 'هذا البيع قيد التسجيل. تأكد من «آخر المبيعات» قبل ما تعيده.',
                'code' => 'sale_in_progress',
            ], 409));
        }

        $response = $next($request);
        $status = $response->getStatusCode();

        if ($status >= 200 && $status < 300) {
            (clone $row)->update(['status' => $status, 'response' => $response->getContent()]);
        } elseif (! $this->wroteSale($request)) {
            (clone $row)->delete(); // nothing was recorded: the same key may try again
        }
        if (random_int(1, 100) === 1) {
            DB::table(self::TABLE)->where('created_at', '<', now()->subDays(3))->delete();
        }

        return $this->mark($response);
    }

    /** Who is selling, and on which sale route. */
    public static function actor(Request $request): string
    {
        $user = $request->user()?->getAuthIdentifier();
        if ($user) {
            return 'user:'.$user;
        }
        $device = (string) $request->header('X-Cashier-Device', '');

        return $device !== ''
            ? 'device:'.hash('sha256', $device.'|'.$request->header('X-Cashier-Staff', ''))
            : 'ip:'.$request->ip();
    }

    private static function scope(Request $request): string
    {
        return hash('sha256', self::actor($request).'|'.$request->path());
    }

    /** Did this request really leave a sale in the database? (A rolled back one does not count.) */
    private function wroteSale(Request $request): bool
    {
        foreach ((array) $request->attributes->get(self::WRITTEN, []) as [$class, $id]) {
            if (in_array($class, [SaleReceipt::class, PartnerSale::class], true) && $class::query()->whereKey($id)->exists()) {
                return true;
            }
        }

        return false;
    }

    private function mark(Response $response): Response
    {
        $response->headers->set('X-Sale-Dedupe', '1');

        return $response;
    }
}
