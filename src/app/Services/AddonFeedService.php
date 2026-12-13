<?php

namespace App\Services;

use App\Models\User;
use App\Support\Game;
use App\Support\Money;
use App\Support\Utc;
use Illuminate\Support\Facades\DB;

/**
 * What /wfl import carries, for one user and game: open positions, the summary, how fresh the
 * prices are and per-item expiry counts (so the tooltip knows expiries from before the addon). Built from PositionsService, so the numbers match the screens; derived fields stay
 * null until an item has enough history. AddonImportString encodes it. Money is copper (per unit
 * for prices).
 */
class AddonFeedService
{
    public function __construct(private PositionsService $positions) {}

    /**
     * @return array<string, mixed>
     */
    public function forUser(User $user, string $game = Game::RETAIL): array
    {
        $portfolio = $this->positions->forUser($user, $game);
        $open = $portfolio->open();
        $cap = (int) config('ledger.addon.max_positions');
        $fresh = Freshness::for($user, $game);

        return [
            'game' => $game,
            'generated_at' => $fresh->now,
            'through' => $this->through($user, $game),
            'margin' => (float) $user->target_margin_pct,
            'prices_at' => $fresh->pricesAt,
            'prices_stale' => $fresh->pricesStale(),
            'summary' => [
                'realized' => $portfolio->summary['realized'],
                'unrealized' => $portfolio->summary['unrealized'],
                'stock_at_floor' => $portfolio->summary['stock_at_floor'],
            ],
            'truncated' => count($open) > $cap,
            'positions' => array_map($this->position(...), array_slice($open, 0, $cap)),
            'expiries' => ExpiryStats::forItems($user, $game, null, $cap),
        ];
    }

    /**
     * The newest sale, expiry, cancel, buy or lost deposit the site holds for the game (epoch, null
     * when none). The addon replays only its own records after it, so nothing is counted twice.
     */
    private function through(User $user, string $game): ?int
    {
        $tables = IngestService::LOG_TABLES + ['ah_deposits' => 'at'];
        $query = null;

        foreach ($tables as $table => $column) {
            $part = DB::table($table)->ownedBy($user)->inGame($game)->selectRaw("max($column) as t");
            $query = $query === null ? $part : $query->unionAll($part);
        }

        $newest = DB::query()->fromSub($query, 'm')->max('t');

        return $newest === null ? null : Utc::ts($newest);
    }

    /**
     * @return array<string, mixed>
     */
    private function position(PositionRow $p): array
    {
        return [
            'item_id' => $p->itemId,
            'held' => $p->held,
            'avg_cost' => $p->avgCost === null ? null : Money::round($p->avgCost),
            'break_even' => $p->breakEven === null ? null : (int) ceil($p->breakEven),
            'target_sell' => $p->targetSell === null ? null : (int) ceil($p->targetSell),
            'floor' => $p->floor,
            'recent' => $p->recent,
            'typical' => $p->typical,
            'unrealized' => $p->unrealized,
            'status' => $p->status,
            'market' => $p->market,
            'stats_ready' => $p->statsReady,
        ];
    }
}
