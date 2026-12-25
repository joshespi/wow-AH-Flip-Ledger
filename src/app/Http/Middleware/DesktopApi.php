<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards /api/v1/* before authentication: 404 while the desktop app is switched off, then a per-IP
 * request budget, so floods of bad or missing tokens are limited too. Route middleware can't do
 * this (Laravel's priority sorting runs Authenticate first), so it is global and checks the path.
 */
class DesktopApi
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('api/v1/*')) {
            return $next($request);
        }

        if (! config('ledger.desktop.enabled')) {
            return response()->json(['status' => 'unavailable', 'message' => 'Not found.'], 404);
        }

        $key = 'desktop-api-ip:'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, config('ledger.desktop.per_ip_per_minute'))) {
            return response()->json(
                ['status' => 'throttled', 'message' => 'Too many requests. Slow down.'],
                429,
                ['Retry-After' => RateLimiter::availableIn($key)],
            );
        }

        RateLimiter::hit($key, 60);

        return $next($request);
    }
}
