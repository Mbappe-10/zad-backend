<?php

namespace App\Http\Middleware;

use App\Models\AppProfile;
use App\Models\PersonalAccessToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

/**
 * An app sign-in ends a day after its last use, not a day after the sign-in: whoever opens the app every day stays
 * signed in (signing out also stops the phone's order alerts). The dashboard, a partner and its team, and a cashier
 * page that only refreshes itself are left as they are.
 */
class KeepAppSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $token = $request->user()?->currentAccessToken();
        if ($response->getStatusCode() < 400 && $token !== null && $token::class === PersonalAccessToken::class && $token->expires_at !== null
            && ! EnsureDashboardToken::isDashboardToken($token)
            && $token->expires_at->isFuture()
            // One write an hour at most.
            && $token->expires_at->lt(now()->addHours(EnsureDashboardToken::APP_SESSION_HOURS)->subHour())
            && $this->counts($request) && ! self::isPartner((int) $request->user()->getAuthIdentifier())) {
            $token->forceFill(['expires_at' => now()->addHours(EnsureDashboardToken::APP_SESSION_HOURS)])->save();
        }

        return $response;
    }

    private function counts(Request $request): bool
    {
        return ! str_contains($request->path(), 'v1/app/partner') && ! str_contains($request->path(), '/cashier')
            || KeepCashierSession::isWork($request);
    }

    /** A partner, or someone on a partner's team. */
    public static function isPartner(int $userId): bool
    {
        if (! Schema::hasTable('partner_accounts')) {
            return false;
        }
        $family = AppProfile::query()->where('user_id', $userId)->value('productive_family_id');
        if ($family !== null && DB::table('partner_accounts')->where('productive_family_id', $family)->exists()) {
            return true;
        }

        return Schema::hasTable('partner_members') && DB::table('partner_members as m')
            ->join('users as u', DB::raw('LOWER(u.email)'), '=', DB::raw('LOWER(m.email)'))
            ->where('u.id', $userId)->where('m.status', 'active')->exists();
    }
}
