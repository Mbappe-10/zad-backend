<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Writes one log line for any request slower than zad_runtime.slow_request_ms,
 * with how many database queries it made, so slow screens can be found in the
 * Render logs (search for "ZAD-SLOW").
 */
class LogSlowRequests
{
    public function handle(Request $request, Closure $next): Response
    {
        $started = microtime(true);
        $queries = 0;
        $queryMs = 0.0;
        DB::listen(function ($query) use (&$queries, &$queryMs): void {
            $queries++;
            $queryMs += (float) $query->time;
        });

        $response = $next($request);

        $ms = (int) round((microtime(true) - $started) * 1000);
        $response->headers->set('Server-Timing', 'app;dur='.$ms.', db;dur='.(int) round($queryMs).';desc="'.$queries.' queries"');
        if ($ms >= (int) config('zad_runtime.slow_request_ms', 800)) {
            Log::warning(sprintf(
                'ZAD-SLOW %s %s %d %dms queries=%d db=%dms',
                $request->method(),
                '/'.ltrim($request->route()?->uri() ?? $request->path(), '/'),
                $response->getStatusCode(),
                $ms,
                $queries,
                (int) round($queryMs),
            ));
        }

        return $response;
    }
}
