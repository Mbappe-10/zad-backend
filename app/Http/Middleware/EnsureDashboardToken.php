<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Dashboard APIs (finance, delivery, workforce, reports, admin…) answer only to a
 * dashboard sign-in. App tokens (Google sign-in for customers, families, drivers)
 * carry every ability, so the token itself is checked, not its abilities.
 *
 * A dashboard token is minted only by AuthController::login, which always sets an
 * expiry and the "dashboard:access" ability. The name alone is not trusted: app
 * sign-in lets the device choose a token name, so a forged name must not pass.
 */
class EnsureDashboardToken
{
    public const TOKEN_NAME = 'zad-admin-dashboard';

    public const ABILITY = 'dashboard:access';

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_unless($user !== null, 401);
        if (method_exists($user, 'isPlatformOwner') && $user->isPlatformOwner()) {
            return $next($request);
        }
        $token = $user->currentAccessToken();
        abort_unless(self::isDashboardToken($token), 403, 'هذه الخدمة للوحة التحكم فقط.');

        return $next($request);
    }

    public static function isDashboardToken(mixed $token): bool
    {
        return $token instanceof PersonalAccessToken
            && $token->name === self::TOKEN_NAME
            && $token->expires_at !== null
            && in_array(self::ABILITY, (array) $token->abilities, true);
    }

    /** Hours an app sign-in (family, owner, driver, customer) stays signed in after its last use (KeepAppSession). */
    public const APP_SESSION_HOURS = 24;

    /** A partner's sign-in keeps its own six hours and is never moved. */
    public const PARTNER_SESSION_HOURS = 6;

    public static function appSessionExpiry(?\App\Models\User $user = null): \DateTimeInterface
    {
        return now()->addHours($user !== null && KeepAppSession::isPartner((int) $user->id)
            ? self::PARTNER_SESSION_HOURS
            : self::APP_SESSION_HOURS);
    }

    public static function partnerSessionExpiry(): \DateTimeInterface
    {
        return now()->addHours(self::PARTNER_SESSION_HOURS);
    }

    /** Token name for an app/device sign-in: never one the dashboard would accept. */
    public static function appTokenName(?string $deviceName, string $fallback = 'zad-mobile-app'): string
    {
        $name = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', (string) $deviceName) ?? '');
        if ($name === '' || str_starts_with(mb_strtolower($name), 'zad-admin')) {
            return $fallback;
        }

        return mb_substr($name, 0, 100);
    }
}
