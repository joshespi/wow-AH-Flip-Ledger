<?php

namespace App\Http\Middleware;

use App\Support\LedgerCache;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bumps the ledger cache version of users written to before the response is sent: under php-fpm
 * terminate runs after the client has it, so a redirect after a write could read the old replay.
 * Transactions are committed by now; the terminating hook stays as the backstop (commands).
 */
class FlushLedgerCache
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        LedgerCache::instance()->flush();

        return $response;
    }
}
