<?php

namespace App\Http\Middleware;

use App\Services\Partners\PartnerFamilyService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Family portal session: its own hashed token, separate from Sanctum, so a family token
 * can never reach any other Zad API.
 */
class PartnerFamilySessionAuth
{
    public function __construct(private readonly PartnerFamilyService $families) {}

    public function handle(Request $request, Closure $next): Response
    {
        $family = $this->families->familyForToken($request->bearerToken());
        if (! $family) {
            return response()->json(['message' => 'انتهت الجلسة. ادخل بجوالك ورمزك.'], 401);
        }
        $request->attributes->set('partner_family', $family);

        return $next($request);
    }
}
