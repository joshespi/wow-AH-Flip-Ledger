<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Caches a user's full ledger replay per game (PositionsService), so pages, the scoreboard and
 * alerts don't re-read and replay the whole history between writes. The market join stays live.
 *
 * Entries are keyed by a per-user version token. A write (User::assertWritable(), which every
 * write service calls first, and ingest's caller) marks the user changed: this process stops
 * reading or storing their entries at once, and the token is replaced once its transactions
 * committed: by FlushLedgerCache before a web response is sent (so a redirect after a write never
 * reads the old replay), else when the command terminates. A replay that raced the write was
 * stored under the old token and is never read again. Only arrays and scalars are stored. A cache
 * store that fails (an entry too large for the database store) is reported and skipped.
 */
final class LedgerCache
{
    private const TTL = Utc::DAY;

    /** @var array<int, true> users written to in this process, not yet bumped */
    private array $changed = [];

    private bool $hooked = false;

    /** One per application instance (a request, a command, a test). */
    public static function instance(): self
    {
        if (! app()->bound(self::class)) {
            app()->instance(self::class, new self);
        }

        return app(self::class);
    }

    /** The user's ledger changes (or may): bypass the cache now, bump the version after the response (or at termination). */
    public static function changed(User $user): void
    {
        $cache = self::instance();
        $cache->changed[(int) $user->id] = true;

        if (! $cache->hooked) {
            $cache->hooked = true;
            app()->terminating(fn () => $cache->flush());
        }
    }

    /**
     * $build() when this process wrote to the user's ledger, else the cached value.
     *
     * @template T of array
     *
     * @param  callable(): T  $build
     * @return T
     */
    public static function remember(User $user, string $game, callable $build): array
    {
        $cache = self::instance();
        $id = (int) $user->id;

        if (isset($cache->changed[$id])) {
            return $build();
        }

        $started = false;
        $built = null;

        try {
            // The version is read before the replay, so a write that lands meanwhile leaves this under the old one.
            return Cache::remember(self::key($id, $game, self::version($id)), self::TTL, function () use ($build, &$started, &$built): array {
                $started = true;

                return $built = $build();
            });
        } catch (\Throwable $e) {
            if ($started && $built === null) {
                throw $e; // the replay itself failed, not the cache
            }

            report($e);

            return $built ?? $build();
        }
    }

    /** Replaces the version of every user changed so far; their old entries are dropped. A second call is a no-op. */
    public function flush(): void
    {
        foreach (array_keys($this->changed) as $id) {
            self::bump($id);
        }

        $this->changed = [];
    }

    private static function bump(int $id): void
    {
        $old = Cache::get(self::versionKey($id));

        if ($old !== null) {
            $keys = [];

            foreach (Game::GAMES as $g) {
                $keys[] = self::key($id, $g, $old);
            }

            Cache::deleteMultiple($keys);
        }

        Cache::forever(self::versionKey($id), Str::random(16));
    }

    private static function version(int $id): string
    {
        return Cache::rememberForever(self::versionKey($id), fn () => Str::random(16));
    }

    private static function versionKey(int $id): string
    {
        return "ledger:{$id}:version";
    }

    private static function key(int $id, string $game, string $version): string
    {
        // v3: one entry with P/L events [ts, pnl, isSale]; older plain and :pnl entries are never read.
        return "ledger:{$id}:{$game}:{$version}:v3";
    }
}
