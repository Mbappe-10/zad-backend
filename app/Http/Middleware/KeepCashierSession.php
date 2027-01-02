<?php

namespace App\Http\Middleware;

use App\Models\AppProfile;
use App\Models\PersonalAccessToken;
use App\Models\Store;
use App\Services\App\CashierReviewService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A shop that is selling is not signed out in the middle of it: real work at the cashier moves the end of the
 * sign-in to 12 hours from now. A page left open only refreshes itself, and that does not count. A partner's
 * cashier, the dashboard and tokens without an end are left as they are.
 */
class KeepCashierSession
{
    public const HOURS = 12;

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $token = $request->user()?->currentAccessToken();
        if ($response->getStatusCode() < 400 && $token !== null && $token::class === PersonalAccessToken::class && $token->expires_at !== null
            && ! EnsureDashboardToken::isDashboardToken($token)
            // One write in half an hour at most.
            && $token->expires_at->lt(now()->addHours(self::HOURS)->subMinutes(30))
            && self::isWork($request) && ! $this->isPartner((int) $request->user()->getAuthIdentifier())) {
            $token->forceFill(['expires_at' => now()->addHours(self::HOURS)])->save();
        }

        return $response;
    }

    public static function isWork(Request $request): bool
    {
        $path = $request->path();
        if (! str_contains($path, '/cashier') || preg_match('#/(mirror|live|display)#', $path)) {
            return false;
        }

        return ! $request->isMethod('GET') || preg_match('#/cashier(/products|/credit|/customers|/recent-sales)?$#', $path) === 1;
    }

    private function isPartner(int $userId): bool
    {
        $family = AppProfile::query()->where('user_id', $userId)->value('productive_family_id');
        $store = $family === null ? null : Store::query()->where('productive_family_id', $family)->first();

        return $store === null || CashierReviewService::partnerShop($store);
    }
}
