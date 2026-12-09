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
            'expiries' => $this->expiries($user, $game, $cap),
        ];
    }

    /**
     * Per item with an expiry: expired auctions (rows, not units) all time and since the item's
     * newest auction sale (all when never sold), the newest expiry (epoch) and whether it ever sold. Everything the
     * site holds is at or before `through`. Newest expiries first, at most $cap items.
     *
     * @return list<array{item_id: int, since: int, total: int, last_expired_at: int, sold: bool}>
     */
    private function expiries(User $user, string $game, int $cap): array
    {
        $lastSale = DB::table('tsm_sales')->ownedBy($user)->inGame($game)->where('source', TsmData::SOURCE_AUCTION)
            ->groupBy('item_id')->selectRaw('item_id, max(sold_at) as sold_at');

        return DB::table('tsm_expired as e')->ownedBy($user, 'e.user_id')->inGame($game, 'e.game')
            ->leftJoinSub($lastSale, 's', 's.item_id', '=', 'e.item_id')
            ->groupBy('e.item_id', 's.sold_at')
            ->selectRaw('e.item_id, count(*) as total, sum(case when s.sold_at is null or e.at > s.sold_at then 1 else 0 end) as since, max(e.at) as last_at, s.sold_at')
            ->orderByDesc('last_at')->orderBy('e.item_id')
            ->limit($cap)
            ->get()
            ->map(fn (object $r): array => [
                'item_id' => (int) $r->item_id,
                'since' => (int) $r->since,
                'total' => (int) $r->total,
                'last_expired_at' => Utc::ts($r->last_at),
                'sold' => $r->sold_at !== null,
            ])
            ->all();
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
