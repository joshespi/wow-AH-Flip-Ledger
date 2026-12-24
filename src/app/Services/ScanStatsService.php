<?php

namespace App\Services;

use App\Models\User;
use App\Support\AuctionMarket;
use App\Support\Bounds;
use App\Support\Bulk;
use App\Support\MarketHome;
use App\Support\MarketStats;
use App\Support\Rows;
use App\Support\Samples;
use App\Support\Stats;
use App\Support\Utc;
use Generator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

/**
 * Prices for games with no Blizzard feed (Forever, Classic): the user's own addon scans, stored
 * hourly in scan_prices, and the item_stats-shaped numbers computed from them in scan_stats. Per
 * user, so nobody else's upload can move them. Same rules as PriceStatsService (windows anchored
 * at the newest scan, `days_of_data` for the min_days gate), per market (AuctionMarket: each has its
 * own newest scan and days), except there is no sold-per-day estimate: scans are too sparse to tell
 * sales from cancels.
 */
class ScanStatsService
{
    /**
     * Per user, region and game, from store() until recompute() uses it, by market key: the newest
     * scan hour before store()'s first write, and the item ids of every upsert chunk that changed a
     * row since (a repeat upload of the same scans changes none). Lives with this
     * instance (one ingest): store() runs inside the ingest transaction and its counts are saved on
     * the upload, so the ids cannot ride back through the caller. Anything else recomputes in full.
     *
     * @var array<string, array{anchors: array<string, string>, ids: array<string, array<int, true>>}>
     */
    private array $touched = [];

    /**
     * Stores the valid rows of an upload's price scans, one per market, item and hour. The newest scan of an
     * hour wins, in the file and against what an earlier upload stored (`scanned_at`). The first
     * scan wins ties. A realm keeps the spelling already stored (realmSpelling()).
     *
     * @param  iterable<array<string, string>>  $rows  parsed scan rows
     * @return array{seen: int} seen: valid scans in the file (one per market, item and hour), written or not
     */
    public function store(User $user, string $game, iterable $rows, ?int $now = null): array
    {
        $key = self::key($user, $game);
        $stored = MarketStats::newestScans($user, $game);
        $this->touched[$key] ??= ['anchors' => array_map(fn (array $m): string => $m['taken_at'], $stored), 'ids' => []];
        $realms = array_column($stored, 'market');

        if (($home = MarketHome::stored($user, $game)) !== null) {
            $realms[] = $home;
        }

        $seen = Bulk::upsertNewer('scan_prices', $this->hourlySamples($user, $game, $rows, $this->realmSpelling($realms), $now), ['user_id', 'region', 'game', 'realm', 'house', 'taken_at', 'item_id'], ['floor', 'quantity', 'num_auctions'], 'scanned_at',
            function (array $chunk) use ($key): void {
                foreach ($chunk as $r) {
                    $this->touched[$key]['ids'][AuctionMarket::of($r['realm'], $r['house'])->key()][$r['item_id']] = true;
                }
            });

        return ['seen' => $seen];
    }

    /**
     * One spelling per realm: the first of $markets that means it, else the first one asked for. So
     * "Area52" and "area52" are one market on SQLite as on MariaDB, and one array key here.
     *
     * @param  list<AuctionMarket>  $markets  already stored
     * @return callable(string): string
     */
    private function realmSpelling(array $markets): callable
    {
        $known = $seen = [];

        foreach ($markets as $m) {
            $known[AuctionMarket::realmKey($m->realm)] ??= $m->realm;
        }

        return static function (string $realm) use (&$known, &$seen): string {
            return $seen[$realm] ??= $known[AuctionMarket::realmKey($realm)] ??= $realm;
        };
    }

    /**
     * @param  iterable<array<string, string>>  $rows
     * @param  callable(string): string  $spelling
     */
    private function hourlySamples(User $user, string $game, iterable $rows, callable $spelling, ?int $now): Generator
    {
        return Samples::newest($rows, static function (array $r) use ($spelling, $now): ?array {
            $time = Bounds::count($r['time'] ?? null);
            $item = Bounds::count($r['item'] ?? null);
            $floor = Bounds::count($r['floor'] ?? null);
            $qty = Bounds::count($r['quantity'] ?? null, Bounds::MAX_INVENTORY);
            $auctions = Bounds::count($r['auctions'] ?? null, Bounds::MAX_QTY);

            if ($time === null || $item === null || $floor === null || $qty === null || $auctions === null
                || ! Bounds::validItemId($item) || ! Bounds::validPrice($floor, 1) || $qty < 1
                || ! Bounds::plausibleTime($time, Bounds::SAMPLE_CLOCK_SLACK, $now)) {
                return null;
            }

            $hour = intdiv($time, Utc::HOUR) * Utc::HOUR;

            $market = AuctionMarket::of($r['realm'] ?? '', $r['house'] ?? '');
            $realm = $market->known() ? $spelling($market->realm) : '';

            return [$hour.':'.$item.':'.$realm.'|'.$market->house, [$time, $hour, $item, $floor, $qty, $auctions, $realm, $market->house]];
        }, static function (array $sample) use ($user, $game): array {
            [$time, $hour, $item, $floor, $qty, $auctions, $realm, $house] = $sample;

            return [
                'user_id' => $user->id, 'region' => $user->region, 'game' => $game, 'realm' => $realm, 'house' => $house,
                'taken_at' => Utc::sql($hour), 'scanned_at' => Utc::sql($time),
                'item_id' => $item, 'floor' => $floor, 'quantity' => $qty, 'num_auctions' => $auctions,
            ];
        });
    }

    /**
     * Rebuilds the user's scan_stats for a game, market by market. Runs under the ingest lock (one writer per user).
     * After store() on this instance, only the items whose numbers can have changed are rebuilt
     * (see changedItems()); otherwise, when that cannot be told or is most items, all of them.
     *
     * @return int stats rows written (an item counts once per market)
     */
    public function recompute(User $user, string $game): int
    {
        $key = self::key($user, $game);
        $touched = $this->touched[$key] ?? null;
        unset($this->touched[$key]);

        $all = fn (): Builder => DB::table('scan_stats')->ownedBy($user)->where('region', $user->region)->inGame($game);
        $markets = MarketStats::newestScans($user, $game);

        // Markets with no scan left. Before the rebuilds: a market stored again in another spelling
        // is the same one to MariaDB, and must not lose its new rows.
        foreach (array_diff_key(MarketStats::newestStats($user, $game), $markets) as $gone) {
            $gone['market']->scope($all())->delete();
        }

        // Rows went to a market the table calls otherwise (a spelling only its collation equates).
        if ($touched !== null && array_diff_key($touched['ids'], $markets) !== []) {
            $touched = null;
        }

        $written = 0;

        foreach ($markets as $m => ['market' => $market, 'taken_at' => $newest]) {
            $anchor = Utc::ts($newest);
            $stats = fn (): Builder => $market->scope($all());
            $ids = $touched === null ? null
                : $this->changedItems($user, $game, $market, $touched['anchors'][$m] ?? null, $touched['ids'][$m] ?? [], $anchor, $stats);

            $written += $this->rebuild($user, $game, $market, $anchor, $ids, $stats);
        }

        return $written;
    }

    /**
     * @param  list<int>|null  $ids  every item when null
     * @param  callable(): Builder  $stats  the market's scan_stats
     * @return int rows written
     */
    private function rebuild(User $user, string $game, AuctionMarket $market, int $anchor, ?array $ids, callable $stats): int
    {
        // One null chunk: the whole market.
        $chunks = $ids === null ? [null] : array_chunk($ids, Bulk::CHUNK);
        $out = [];
        foreach ($chunks as $chunk) {
            array_push($out, ...$this->statRows($user, $game, $market, $anchor, self::since($user, $game, $market, $chunk, $anchor, self::WINDOW_DAYS, self::STAT_COLUMNS)->cursor()));
        }

        DB::transaction(function () use ($out, $stats, $chunks) {
            // Replaced whole, or per item: an item with no scan left in the window has nothing to show.
            foreach ($chunks as $chunk) {
                $stats()->when($chunk !== null, fn (Builder $q) => $q->whereIn('item_id', $chunk))->delete();
            }
            Bulk::insertOrIgnore('scan_stats', $out);
        });

        return count($out);
    }

    /** Days of scans the stats are computed from (hist60). */
    private const WINDOW_DAYS = 60;

    private const STAT_COLUMNS = ['item_id', 'taken_at', 'floor', 'quantity', 'num_auctions'];

    /**
     * scan_stats rows from window rows ordered by item and time, anchored at $anchor.
     *
     * @param  iterable<object>  $rows
     * @return list<array<string, mixed>>
     */
    private function statRows(User $user, string $game, AuctionMarket $market, int $anchor, iterable $rows): array
    {
        $from30 = Utc::day(Utc::daysAgo(29, $anchor));
        $dayAgo = Utc::sql(Utc::daysAgo(1, $anchor));

        $now = Utc::sql();
        $out = [];

        foreach (Rows::byItem($rows) as $id => $group) {
            $newest = end($group);
            $recent = Rows::ints(array_filter($group, static fn (object $r): bool => $r->taken_at > $dayAgo), 'floor');

            // A daily median per day, like price_daily's, then the same 30 d and 60 d summaries.
            $medians = array_map(Stats::median(...), self::byDay($group));
            $thirty = array_filter($medians, static fn (int $m, string $day): bool => $day >= $from30, ARRAY_FILTER_USE_BOTH);

            $out[] = [
                'user_id' => $user->id,
                'region' => $user->region,
                'game' => $game,
                'realm' => $market->realm,
                'house' => $market->house,
                'item_id' => $id,
                'taken_at' => $newest->taken_at,
                'floor' => $newest->floor,
                'quantity' => $newest->quantity,
                'num_auctions' => $newest->num_auctions,
                'recent' => $recent === [] ? null : Stats::median($recent),
                'typical' => Stats::median(array_values($thirty ?: $medians)),
                'hist60' => Stats::mean(array_values($medians)),
                'sold_per_day_est' => null,
                'days_of_data' => count($medians),
                'updated_at' => $now,
            ];
        }

        return $out;
    }

    /**
     * The market's items whose stats can differ from what is stored, now that the anchor is $anchor; null
     * when everything must be rebuilt. An item's numbers depend on its own rows in the window, the
     * window's days (fixed while the anchor stays on the same UTC day) and the 24 h cut-off of
     * `recent`. So: the items of chunks store() changed (the rest of such a chunk is rebuilt for
     * nothing), plus items with a scan the moved cut-off now leaves out.
     *
     * @param  string|null  $was  the market's anchor before store(), null when it had no scans
     * @param  array<int, true>  $ids  touched items
     * @param  callable(): Builder  $stats  the market's scan_stats
     * @return list<int>|null
     */
    private function changedItems(User $user, string $game, AuctionMarket $market, ?string $was, array $ids, int $anchor, callable $stats): ?array
    {
        if ($was === null) {
            return null;
        }

        $old = Utc::ts($was);
        $stored = $stats()->max('taken_at');

        if ($anchor < $old || Utc::day($anchor) !== Utc::day($old)
            // Stats not built from the state store() saw (a failed or missed recompute).
            || $stored === null || Utc::ts($stored) !== $old
            // Pruning may have reached into the window since.
            || self::windowStart($old, self::WINDOW_DAYS) < Utc::sql(Utc::daysAgo((int) config('ledger.prices.scan_days')))) {
            return null;
        }

        if ($anchor > $old) {
            $left = MarketStats::scans($user, $game, $market)->where('taken_at', '>', Utc::sql(Utc::daysAgo(1, $old)))
                ->where('taken_at', '<=', Utc::sql(Utc::daysAgo(1, $anchor)))->distinct()->pluck('item_id');

            foreach ($left as $id) {
                $ids[(int) $id] = true;
            }
        }

        // Most items: one full pass is cheaper than chunked per-item reads and deletes.
        if (count($ids) * 2 >= $stats()->count()) {
            return null;
        }

        return array_keys($ids);
    }

    private static function key(User $user, string $game): string
    {
        return $user->id.':'.$user->region.':'.$game;
    }

    /**
     * The scan rows of the last $days UTC days, ending at the newest scan of $ids (every item when null)
     * in one market, ordered by item and time. The one window for scans: recompute(), the scan sparklines and the item
     * chart all read through it and byDay(), so typical and the charts agree. Null when nothing is held.
     *
     * @param  list<int>|null  $ids
     * @param  list<string>  $columns
     * @return array{int, LazyCollection<int, object>}|null [anchor, rows]
     */
    public static function window(User $user, string $game, AuctionMarket $market, ?array $ids, int $days, array $columns = ['item_id', 'taken_at', 'floor']): ?array
    {
        $newest = MarketStats::scans($user, $game, $market)->when($ids !== null, fn (Builder $q) => $q->whereIn('item_id', $ids))->max('taken_at');

        if ($newest === null) {
            return null;
        }

        $anchor = Utc::ts($newest);

        return [$anchor, self::since($user, $game, $market, $ids, $anchor, $days, $columns)->cursor()];
    }

    /**
     * A market's scan rows of $ids (every item when null) in the $days UTC days ending at $anchor, by item and time.
     *
     * @param  list<int>|null  $ids
     * @param  list<string>  $columns
     */
    private static function since(User $user, string $game, AuctionMarket $market, ?array $ids, int $anchor, int $days, array $columns): Builder
    {
        return MarketStats::scans($user, $game, $market)->when($ids !== null, fn (Builder $q) => $q->whereIn('item_id', $ids))
            ->where('taken_at', '>=', self::windowStart($anchor, $days))->orderBy('item_id')->orderBy('taken_at')->select($columns);
    }

    /** Start (database time) of the $days UTC days ending at $anchor's day. */
    private static function windowStart(int $anchor, int $days): string
    {
        return Utc::dayStart(Utc::daysAgo($days - 1, $anchor));
    }

    /**
     * One item's floors grouped by UTC day (`Y-m-d`, oldest first).
     *
     * @param  iterable<object>  $rows  ordered by taken_at
     * @return array<string, list<int>>
     */
    public static function byDay(iterable $rows): array
    {
        $out = [];

        foreach ($rows as $r) {
            $out[Utc::dayOf((string) $r->taken_at)][] = (int) $r->floor;
        }

        return $out;
    }

    /** Deletes scans older than $days (stats were computed from at most 60 d anyway). */
    public function prune(int $days): int
    {
        return DB::table('scan_prices')->where('taken_at', '<', Utc::sql(Utc::daysAgo($days)))->delete();
    }
}
