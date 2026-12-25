<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** 404 while the desktop app is switched off (the web routes; DesktopApi does it for the API). */
class EnsureDesktopEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('ledger.desktop.enabled'), 404);

        return $next($request);
    }
}
