<?php

namespace App\Services;

use App\Models\Trade;
use App\Models\User;
use App\Support\Game;
use App\Support\ItemName;
use App\Support\MarketStats;
use App\Support\Money;
use App\Support\Rows;
use App\Support\Stats;
use App\Support\Utc;
use Illuminate\Support\Facades\DB;

/**
 * Finds items trading cheap against their own history. Only items with enough history
 * (ledger.prices.min_days) are considered, because the filters use derived numbers.
 * Modes (discount, margin, volume, winners; anything else is discount) pick the ranking: cheapest versus typical, biggest margin after the AH cut, fastest
 * sellers (Retail only, see modes()), or items the user has already profited on that are cheap again. Other games rank the user's own addon scans.
 */
class ScanService
{
    public const SPARK_DAYS = 14;

    /**
     * @param  int  $minSoldPerDay  ignored where there is no sold/day (no Blizzard market)
     * @param  ?float  $maxRatio  floor / typical at or under this (0.75 = 25% under)
     * @return list<array<string, mixed>>
     */
    public function scan(User $user, int $minItemId = 0, int $minSoldPerDay = 0, ?float $maxRatio = null, ?int $top = null, string $mode = 'discount', ?string $game = null): array
    {
        $top = max(1, min($top ?? (int) config('ledger.market.scan_default_top'), (int) config('ledger.market.scan_max_top')));
        $net = Money::NET;
        $game ??= $user->activeGame();
        $watchable = WatchlistService::supports($game);

        $query = MarketStats::query($user, $game)
            ->leftJoin('items', 'items.id', '=', 's.item_id')
            ->select('s.item_id', 's.floor', 's.recent', 's.typical', 's.sold_per_day_est', 's.days_of_data')
            ->where('s.days_of_data', '>=', MarketStats::minDays())
            ->where('s.typical', '>', 0)->where('s.floor', '>', 0)
            ->where('s.item_id', '>=', max(0, $minItemId))
            ->when($minSoldPerDay > 0 && Game::hasMarket($game), fn ($q) => $q->where('s.sold_per_day_est', '>=', $minSoldPerDay))
            ->when($maxRatio !== null, fn ($q) => $q->whereRaw('s.floor * 1.0 <= s.typical * ?', [$maxRatio]))
            ->when($watchable, fn ($q) => $q->leftJoin('watchlist_items as w', fn ($j) => $j->on('w.item_id', '=', 's.item_id')->ownedBy($user, 'w.user_id'))
                ->addSelect('w.id as watched'));
        ItemName::joinUser($query, $user, $game, 's.item_id');

        match ($mode) {
            'margin' => $query->whereRaw('s.typical * ? > s.floor', [$net])
                ->orderByRaw('(s.typical * ? - s.floor) desc', [$net]),
            'volume' => $query->whereNotNull('s.sold_per_day_est')->whereRaw('s.floor <= s.typical')
                ->orderByDesc('s.sold_per_day_est'),
            'winners' => $query->whereIn('s.item_id', $this->winnerIds($user, $game) ?: [0])->whereRaw('s.floor <= s.typical')
                ->orderByRaw('s.floor * 1.0 / s.typical'),
            default => $query->orderByRaw('s.floor * 1.0 / s.typical'),
        };

        $rows = $query->orderBy('s.item_id')->limit($top)->get()
            ->map(function ($r) use ($net, $watchable) {
                ['recent' => $recent, 'sold' => $sold] = MarketStats::numbers($r);

                return [
                    'item_id' => $id = (int) $r->item_id,
                    'name' => ItemName::display($r->name, $id),
                    'floor' => (int) $r->floor,
                    'recent' => $recent,
                    'typical' => (int) $r->typical,
                    'sold' => $sold,
                    'ratio' => $r->floor / $r->typical,
                    // Per unit: sell at typical, pay the cut, buy at the floor.
                    'margin' => $margin = Money::round($r->typical * $net) - (int) $r->floor,
                    'roi' => $margin / $r->floor,
                    'knife' => FallingKnife::is((int) $r->floor, $recent, (int) $r->typical),
                    'watched' => $watchable && $r->watched !== null,
                ];
            })->all();

        $spark = $this->sparklines(array_column($rows, 'item_id'), $user, $game);

        return array_map(fn (array $r) => $r + ['spark' => $spark[$r['item_id']] ?? []], $rows);
    }

    /**
     * The rankings a game supports. Volume needs Blizzard's sold/day estimate, so only Retail has it.
     *
     * @return array<string, string>
     */
    public function modes(string $game): array
    {
        return array_filter([
            'discount' => __('Cheapest vs typical'),
            'margin' => __('Best margin'),
            'volume' => Game::hasMarket($game) ? __('Fast sellers') : null,
            'winners' => __('Your past winners'),
        ]);
    }

    /** Most days of price history any item has: how close the scan is to having enough data. */
    public function daysCollected(User $user, ?string $game = null): int
    {
        return (int) MarketStats::query($user, $game ?? $user->activeGame())->max('s.days_of_data');
    }

    /**
     * Items where the user's average sale (stored after the cut) beat their average buy.
     *
     * @return list<int>
     */
    private function winnerIds(User $user, string $game): array
    {
        $buys = DB::table('trades')->ownedBy($user)->inGame($game)->where('side', Trade::SIDE_BUY)->whereNull('craft_id')->where('qty', '>', 0)
            ->groupBy('item_id')->selectRaw('item_id, sum(cost_copper) * 1.0 / sum(qty) as unit')->pluck('unit', 'item_id');

        $sales = DB::table('tsm_sales')->ownedBy($user)->inGame($game)->where('source', TsmData::SOURCE_AUCTION)->where('qty', '>', 0)
            ->groupBy('item_id')->selectRaw('item_id, sum(qty * unit_price_copper) * 1.0 / sum(qty) as unit')->pluck('unit', 'item_id');

        $ids = [];

        foreach ($sales as $id => $unit) {
            if (isset($buys[$id]) && $unit > $buys[$id]) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }

    /**
     * The last SPARK_DAYS daily median floors per item, oldest first, anchored at the newest day held.
     *
     * @param  list<int>  $ids
     * @return array<int, list<int>>
     */
    private function sparklines(array $ids, User $user, string $game): array
    {
        if ($ids === []) {
            return [];
        }

        return Game::hasMarket($game) ? $this->blizzardSparklines($ids, $user->region) : $this->scanSparklines($ids, $user, $game);
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, list<int>>
     */
    private function blizzardSparklines(array $ids, string $region): array
    {
        $newest = DB::table('price_daily')->where('region', $region)->max('day');

        if ($newest === null) {
            return [];
        }

        $out = [];

        foreach (DB::table('price_daily')->where('region', $region)->whereIn('item_id', $ids)
            ->where('day', '>=', Utc::day(Utc::daysAgo(self::SPARK_DAYS - 1, Utc::ts($newest))))
            ->orderBy('item_id')->orderBy('day')->get(['item_id', 'floor_median']) as $d) {
            $out[(int) $d->item_id][] = (int) $d->floor_median;
        }

        return $out;
    }

    /**
     * Daily median floors from the user's own addon scans (no rollup table, so built from the hourly rows).
     *
     * @param  list<int>  $ids
     * @return array<int, list<int>>
     */
    private function scanSparklines(array $ids, User $user, string $game): array
    {
        $window = ScanStatsService::window($user, $game, $ids, self::SPARK_DAYS);
        $out = [];

        foreach (Rows::byItem($window[1] ?? []) as $id => $group) {
            $out[$id] = array_values(array_map(Stats::median(...), ScanStatsService::byDay($group)));
        }

        return $out;
    }
}
