<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Utc;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Notes that a signed-in user was active today (UTC date only), for the public /stats counts.
 * The session remembers the user and day already noted, so only the first request of a day writes;
 * the write runs in terminate(), after the response, so no request waits on it. On the web group,
 * inside StartSession (handle() sets the flag before the session is saved). The (user_id, day) key
 * makes a repeat from another session a no-op.
 */
class RecordActivity
{
    private const SESSION_KEY = 'activity_noted';

    private const PENDING = 'record_activity';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $user = $request->user();

        if ($user && ! $user->readOnly() && $request->hasSession()) {
            $row = ['user_id' => $user->id, 'day' => Utc::day()];
            $mark = $row['user_id'].':'.$row['day'];

            if ($request->session()->get(self::SESSION_KEY) !== $mark) {
                $request->session()->put(self::SESSION_KEY, $mark);
                $request->attributes->set(self::PENDING, $row);
            }
        }

        return $response;
    }

    public function terminate(Request $request, Response $response): void
    {
        if (($row = $request->attributes->get(self::PENDING)) !== null) {
            DB::table('user_activity_days')->insertOrIgnore($row);
        }
    }

    /** For the API, which has no session: only an upload counts, not the app's status checks. */
    public static function note(User $user): void
    {
        DB::table('user_activity_days')->insertOrIgnore(['user_id' => $user->id, 'day' => Utc::day()]);
    }
}
