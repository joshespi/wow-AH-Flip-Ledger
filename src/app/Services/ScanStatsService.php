<?php

namespace App\Services;

use App\Models\User;
use App\Support\Bounds;
use App\Support\Bulk;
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
 * at the newest scan, `days_of_data` for the min_days gate), except there is no sold-per-day
 * estimate: scans are too sparse to tell sales from cancels.
 */
class ScanStatsService
{
    /**
     * What store() saw before its first write, per user, region and game, until recompute() uses it:
     * the anchor then, its window start, and each item's scans in that window as "count:sum of
     * scan times". Scans are only ever added or replaced by a newer scan, so an item whose pair is
     * unchanged has exactly the rows it had. Lives with this instance (one ingest); anything else
     * recomputes in full.
     *
     * @var array<string, array{anchor: string, from: string, items: array<int, string>}|null>
     */
    private array $before = [];

    /**
     * Stores the valid rows of an upload's price scans, one per item per hour. The newest scan of an
     * hour wins, in the file and against what an earlier upload stored (`scanned_at`). The first
     * scan wins ties.
     *
     * @param  iterable<array<string, string>>  $rows  parsed scan rows
     * @return array{seen: int} seen: valid scans in the file (one per item and hour), written or not
     */
    public function store(User $user, string $game, iterable $rows, ?int $now = null): array
    {
        $key = self::key($user, $game);
        if (! array_key_exists($key, $this->before)) {
            $this->before[$key] = $this->fingerprint($user, $game);
        }

        $seen = Bulk::upsertNewer('scan_prices', $this->hourlySamples($user, $game, $rows, $now), ['user_id', 'region', 'game', 'taken_at', 'item_id'], ['floor', 'quantity', 'num_auctions'], 'scanned_at');

        return ['seen' => $seen];
    }

    /** @param iterable<array<string, string>> $rows */
    private function hourlySamples(User $user, string $game, iterable $rows, ?int $now): Generator
    {
        return Samples::newest($rows, static function (array $r) use ($now): ?array {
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

            return [$hour.':'.$item, [$time, $hour, $item, $floor, $qty, $auctions]];
        }, static function (array $sample) use ($user, $game): array {
            [$time, $hour, $item, $floor, $qty, $auctions] = $sample;

            return [
                'user_id' => $user->id, 'region' => $user->region, 'game' => $game,
                'taken_at' => Utc::sql($hour), 'scanned_at' => Utc::sql($time),
                'item_id' => $item, 'floor' => $floor, 'quantity' => $qty, 'num_auctions' => $auctions,
            ];
        });
    }

    /**
     * Rebuilds the user's scan_stats for a game. Runs under the ingest lock (one writer per user).
     * After store() on this instance, only the items whose numbers can have changed are rebuilt
     * (see changedItems()); otherwise, or when that cannot be told, all of them.
     *
     * @return int items written
     */
    public function recompute(User $user, string $game): int
    {
        $key = self::key($user, $game);
        $before = $this->before[$key] ?? null;
        unset($this->before[$key]);

        $stats = fn (): Builder => DB::table('scan_stats')->ownedBy($user)->where('region', $user->region)->inGame($game);
        $newest = MarketStats::scans($user, $game)->max('taken_at');

        if ($newest === null) {
            $stats()->delete();

            return 0;
        }

        $anchor = Utc::ts($newest);
        $ids = $before === null ? null : $this->changedItems($user, $game, $before, $anchor, $stats);

        if ($ids === null) {
            $out = $this->statRows($user, $game, $anchor, self::since($user, $game, null, $anchor, self::WINDOW_DAYS, self::STAT_COLUMNS)->cursor());

            DB::transaction(function () use ($out, $stats) {
                // Replaced whole: items with no scan left in the window have nothing to show.
                $stats()->delete();
                Bulk::insertOrIgnore('scan_stats', $out);
            });

            return count($out);
        }

        $out = [];
        foreach (array_chunk($ids, Bulk::CHUNK) as $chunk) {
            array_push($out, ...$this->statRows($user, $game, $anchor, self::since($user, $game, $chunk, $anchor, self::WINDOW_DAYS, self::STAT_COLUMNS)->cursor()));
        }

        DB::transaction(function () use ($out, $stats, $ids) {
            foreach (array_chunk($ids, Bulk::CHUNK) as $chunk) {
                $stats()->whereIn('item_id', $chunk)->delete();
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
    private function statRows(User $user, string $game, int $anchor, iterable $rows): array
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
     * The items whose stats can differ from what is stored, now that the anchor is $anchor; null
     * when everything must be rebuilt. An item's numbers depend on its own rows in the window, the
     * window's days (fixed while the anchor stays on the same UTC day) and the 24 h cut-off of
     * `recent`. So: items whose rows changed, plus items with a scan the moved cut-off now leaves out.
     *
     * @param  array{anchor: string, from: string, items: array<int, string>}  $before
     * @param  callable(): Builder  $stats  the user's scan_stats for the game (recompute()'s scope)
     * @return list<int>|null
     */
    private function changedItems(User $user, string $game, array $before, int $anchor, callable $stats): ?array
    {
        $old = Utc::ts($before['anchor']);
        $stored = $stats()->max('taken_at');

        if ($anchor < $old || Utc::day($anchor) !== Utc::day($old)
            // Stats not built from the state store() saw (a failed or missed recompute).
            || $stored === null || Utc::ts($stored) !== $old
            // Pruning may have reached into the window since.
            || $before['from'] < Utc::sql(Utc::daysAgo((int) config('ledger.prices.scan_days')))) {
            return null;
        }

        $ids = [];
        foreach ($this->itemPrints($user, $game, $before['from']) as $id => $print) {
            if (($before['items'][$id] ?? null) !== $print) {
                $ids[$id] = true;
            }
        }

        if ($anchor > $old) {
            $left = MarketStats::scans($user, $game)->where('taken_at', '>', Utc::sql(Utc::daysAgo(1, $old)))
                ->where('taken_at', '<=', Utc::sql(Utc::daysAgo(1, $anchor)))->distinct()->pluck('item_id');

            foreach ($left as $id) {
                $ids[(int) $id] = true;
            }
        }

        return array_keys($ids);
    }

    /** @return array{anchor: string, from: string, items: array<int, string>}|null null when nothing is stored */
    private function fingerprint(User $user, string $game): ?array
    {
        $newest = MarketStats::scans($user, $game)->max('taken_at');

        if ($newest === null) {
            return null;
        }

        $from = self::windowStart(Utc::ts($newest), self::WINDOW_DAYS);

        return ['anchor' => (string) $newest, 'from' => $from, 'items' => $this->itemPrints($user, $game, $from)];
    }

    /**
     * Per item from $from on: "count:sum of scan times". A replacement always has a later scan
     * time, so any change moves the pair.
     *
     * @return array<int, string>
     */
    private function itemPrints(User $user, string $game, string $from): array
    {
        $time = DB::getDriverName() === 'sqlite'
            ? "cast(strftime('%Y%m%d%H%M%S', scanned_at) as integer)"
            : 'cast(scanned_at + 0 as unsigned)';

        $out = [];
        foreach (MarketStats::scans($user, $game)->where('taken_at', '>=', $from)->groupBy('item_id')
            ->selectRaw("item_id, count(*) as n, sum({$time}) as s")->cursor() as $r) {
            $out[(int) $r->item_id] = $r->n.':'.$r->s;
        }

        return $out;
    }

    private static function key(User $user, string $game): string
    {
        return $user->id.':'.$user->region.':'.$game;
    }

    /**
     * The scan rows of the last $days UTC days, ending at the newest scan of $ids (every item when null),
     * ordered by item and time. The one window for scans: recompute(), the scan sparklines and the item
     * chart all read through it and byDay(), so typical and the charts agree. Null when nothing is held.
     *
     * @param  list<int>|null  $ids
     * @param  list<string>  $columns
     * @return array{int, LazyCollection<int, object>}|null [anchor, rows]
     */
    public static function window(User $user, string $game, ?array $ids, int $days, array $columns = ['item_id', 'taken_at', 'floor']): ?array
    {
        $newest = MarketStats::scans($user, $game)->when($ids !== null, fn (Builder $q) => $q->whereIn('item_id', $ids))->max('taken_at');

        if ($newest === null) {
            return null;
        }

        $anchor = Utc::ts($newest);

        return [$anchor, self::since($user, $game, $ids, $anchor, $days, $columns)->cursor()];
    }

    /**
     * Scan rows of $ids (every item when null) in the $days UTC days ending at $anchor, by item and time.
     *
     * @param  list<int>|null  $ids
     * @param  list<string>  $columns
     */
    private static function since(User $user, string $game, ?array $ids, int $anchor, int $days, array $columns): Builder
    {
        return MarketStats::scans($user, $game)->when($ids !== null, fn (Builder $q) => $q->whereIn('item_id', $ids))
            ->where('taken_at', '>=', self::windowStart($anchor, $days))->orderBy('item_id')->orderBy('taken_at')->select($columns);
    }

    /** Start (database time) of the $days UTC days ending at $anchor's day. */
    private static function windowStart(int $anchor, int $days): string
    {
        return Utc::day(Utc::daysAgo($days - 1, $anchor)).' 00:00:00';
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
