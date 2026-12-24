<?php

namespace App\Services;

use App\Models\FetchRun;
use App\Models\Upload;
use App\Models\User;
use App\Support\AuctionMarket;
use App\Support\Game;
use App\Support\Utc;

/**
 * How old the data behind the screens is, for the page header.
 *
 * TSM only writes its file on /reload or logout, so "TSM saved" is the file's own time (as the
 * browser reported it), falling back to when we received the upload. It goes
 * stale after the user's `stale_minutes`.
 *
 * "Prices" is Blizzard's own snapshot time from the newest successful fetch run (falling back
 * to when that run finished). Prices are stale when that snapshot time is older than
 * `ledger.prices.stale_hours` (an "unchanged" run counts as good, so Blizzard publishing nothing
 * new still ages it), or when the most recent fetch failed. Scans never go stale here, and are the
 * home market's (`market`).
 */
final readonly class Freshness
{
    public function __construct(
        public ?int $tsmSavedAt,
        public ?int $pricesAt,
        public bool $lastFetchFailed,
        public int $staleMinutes,
        public int $now,
        public bool $scans = false,
        public ?AuctionMarket $market = null,
    ) {}

    public static function for(User $user, string $game): self
    {
        $upload = $user->uploads()->inGame($game)->succeeded()->newest()->first(['file_mtime', 'received_at']);

        return Game::market($game)->freshness($user, ($upload?->file_mtime ?? $upload?->received_at)?->getTimestamp());
    }

    /** The auction house the prices are from ("Area52 · Horde"); null when the game has none or it is not known. */
    public function marketLabel(): ?string
    {
        return $this->market?->known() ? $this->market->label() : null;
    }

    public function tsmStale(): bool
    {
        return $this->tsmSavedAt !== null && $this->now - $this->tsmSavedAt > $this->staleMinutes * 60;
    }

    public function pricesStale(): bool
    {
        return $this->lastFetchFailed
            || (! $this->scans && $this->pricesAt !== null && FetchRun::staleAt($this->pricesAt, $this->now));
    }

    /** "just now", "5 min ago", "3 h ago", "2 d ago": coarse on purpose. */
    public function ago(int $ts): string
    {
        $seconds = max(0, $this->now - $ts);

        return $seconds < 90 ? __('just now') : __(':age ago', ['age' => match (true) {
            $seconds < Utc::HOUR => intdiv($seconds, 60).' min',
            $seconds < Utc::DAY => intdiv($seconds, Utc::HOUR).' h',
            default => intdiv($seconds, Utc::DAY).' d',
        }]);
    }
}
