<?php

namespace App\Services;

use App\Models\Trade;
use App\Models\Upload;
use App\Models\User;
use App\Support\Game;
use App\Support\Money;
use App\Support\TsmSpan;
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
    public function forUser(User $user, string $game): array
    {
        $portfolio = $this->positions->forUser($user, $game, events: false);
        $open = $portfolio->open();
        $cap = (int) config('ledger.addon.max_positions');
        $fresh = Freshness::for($user, $game);
        $shown = array_slice($open, 0, $cap);
        $span = TsmSpan::get($user, $game);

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
            'positions' => array_map($this->position(...), $shown),
            'expiries' => ExpiryStats::forItems($user, $game, null, $cap),
            'saved_at' => $this->savedAt($user, $game),
            'tsm_span' => $span === null ? null : [Utc::ts($span[0]), Utc::ts($span[1])],
            'tracked' => $this->tracked($user, $game, $shown, $cap),
        ];
    }

    /**
     * When the newest addon file the site holds for the game was saved (its mtime, epoch), null when
     * none. The addon replays its own records added after its save at or before this time, so a
     * back-dated mail collected after the upload still counts. Addon uploads are the ones whose
     * origin is addon (older rows were backfilled by the migration that added the column).
     */
    private function savedAt(User $user, string $game): ?int
    {
        $newest = Upload::ownedBy($user)->inGame($game)->succeeded()
            ->where('origin', TsmData::ORIGIN_ADDON)->max('file_mtime');

        return $newest === null ? null : Utc::ts($newest);
    }

    /**
     * Items the ledger tracks (a buy or crafted product), so the addon books a lost deposit only
     * where the site would: the open positions sent (with their exact cost basis), then held-0
     * items newest buy first, each part capped. `sold` = it has an auction sale (ExpiryStats' rule).
     *
     * @param  list<PositionRow>  $open
     * @return list<array{item_id: int, cost: ?int, sold: bool}>
     */
    private function tracked(User $user, string $game, array $open, int $cap): array
    {
        $cost = [];
        foreach ($open as $p) {
            $cost[$p->itemId] = $p->costBasis;
        }

        $closed = Trade::ownedBy($user)->inGame($game)->whereIn('side', [Trade::SIDE_BUY, Trade::SIDE_CRAFTIN])
            ->when($cost !== [], fn ($q) => $q->whereNotIn('item_id', array_keys($cost)))
            ->groupBy('item_id')->selectRaw('item_id, max(traded_at) as last_at')
            ->orderByDesc('last_at')->orderBy('item_id')->limit($cap)->pluck('item_id');
        foreach ($closed as $id) {
            $cost[(int) $id] = null;
        }

        if ($cost === []) {
            return [];
        }

        $sold = LedgerEvents::auctionSales($user, $game)
            ->whereIntegerInRaw('item_id', array_keys($cost))->distinct()->pluck('item_id')
            ->mapWithKeys(fn ($id) => [(int) $id => true])->all();

        $out = [];
        foreach ($cost as $id => $c) {
            $out[] = ['item_id' => $id, 'cost' => $c, 'sold' => isset($sold[$id])];
        }

        return $out;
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
