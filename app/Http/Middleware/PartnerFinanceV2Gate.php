<?php

namespace App\Http\Middleware;

use App\Services\Partners\PartnerSettings;
use Closure;
use Illuminate\Http\Request;

/** Keeps this release's agency / collection / settlement / tax features off until the owner turns them on. */
class PartnerFinanceV2Gate
{
    public function handle(Request $request, Closure $next)
    {
        if (! app(PartnerSettings::class)->financeV2Enabled()) {
            return response()->json([
                'message' => 'هذه الميزة قيد المراجعة النظامية والمحاسبية ولم تُفعّل بعد.',
                'feature' => 'partners.financeV2Enabled',
            ], 403);
        }

        return $next($request);
    }
}
