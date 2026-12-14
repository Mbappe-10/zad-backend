<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        // Only the owner's signed self-order preview may sit in a frame, and only inside Zad Sync's own sites.
        if ($response->headers->has('X-Zad-Preview-Frame')) {
            $response->headers->remove('X-Zad-Preview-Frame');
            $response->headers->set('Content-Security-Policy',
                "frame-ancestors 'self' https://cashier.zadsync.com https://zadsync.com https://www.zadsync.com https://zad-sync-sa.onrender.com http://localhost:*");
        } else {
            $response->headers->set('X-Frame-Options', 'DENY');
        }
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(self)');
        $response->headers->set('Cross-Origin-Opener-Policy', 'same-origin');
        /*
         * Public media responses intentionally opt in to cross-origin use.
         * Keep that controller-level value so the Flutter Web site and a
         * future custom domain can display legacy catalog/storage files.
         */
        if (! $response->headers->has('Cross-Origin-Resource-Policy')) {
            $response->headers->set(
                'Cross-Origin-Resource-Policy',
                'same-site',
            );
        }

        if (app()->environment('production') && $request->isSecure()) {
            $response->headers->set(
                'Strict-Transport-Security',
                'max-age=31536000; includeSubDomains; preload',
            );
        }

        return $response;
    }
}
