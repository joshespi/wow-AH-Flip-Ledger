<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The one rule for showing derived market numbers (recent, typical, 60d, sold per day): only
 * once an item has ledger.prices.min_days of snapshot history. The floor is exact and never
 * gated. Works on any row shaped like item_stats (`days_of_data` plus the numbers), including a
 * left join that found no stats at all (null).
 */
final class MarketStats
{
    public static function minDays(): int
    {
        return (int) config('ledger.prices.min_days');
    }

    /**
     * The item_stats rows for $ids in the user's region, keyed by item id: Blizzard's (shared) for
     * Retail, the user's own addon scans (scan_stats, the same columns) for the other games. One
     * market's, so an item has one row: the home market unless $market says another.
     *
     * @param  list<int>  $ids
     * @return array<int, object>
     */
    public static function forItems(User $user, string $game, array $ids, ?AuctionMarket $market = null): array
    {
        if ($ids === []) {
            return [];
        }

        return self::query($user, $game, $market)->whereIn('s.item_id', $ids)->get()->keyBy('item_id')->all();
    }

    /** Stats rows aliased `s` in the user's region: Blizzard's item_stats for Retail, the user's own scan_stats otherwise ($market: the home market when null). */
    public static function query(User $user, string $game, AuctionMarket|MarketScope|null $market = null): Builder
    {
        return Game::market($game)->statsQuery($user, $market);
    }

    /**
     * The user's own hourly addon scans (scan_prices) for a game in their region, of one market or,
     * said out loud, all of them. The only scope for that table.
     */
    public static function scans(User $user, string $game, AuctionMarket|MarketScope $market): Builder
    {
        $query = DB::table('scan_prices')->ownedBy($user)->inGame($game)->where('region', $user->region);

        return $market instanceof AuctionMarket ? $market->scope($query) : $query;
    }

    /** When in $hour (a `taken_at`) $market was last scanned. Reads every row of that hour. */
    public static function scannedAt(User $user, string $game, AuctionMarket $market, string $hour): string
    {
        return (string) self::scans($user, $game, $market)->where('taken_at', $hour)->max('scanned_at');
    }

    /**
     * The markets with scans and the newest scan hour of each, in display order. Steps from realm to
     * realm through the primary key: a group by would read every scan the user has.
     *
     * @return array<string, array{market: AuctionMarket, taken_at: string}> by AuctionMarket::key()
     */
    public static function newestScans(User $user, string $game): array
    {
        $scans = fn (): Builder => self::scans($user, $game, MarketScope::All);
        $out = [];
        $realm = $scans()->min('realm');

        while ($realm !== null) {
            // Only the unknown market has no realm.
            $houses = $realm === '' ? [AuctionHouse::UNKNOWN] : AuctionHouse::HOUSES;
            $query = DB::query()->selectSub($scans()->where('realm', '>', $realm)->selectRaw('min(realm)'), 'next_realm');

            foreach ($houses as $house) {
                $query->selectSub(AuctionMarket::of($realm, $house)->scope($scans())->selectRaw('max(taken_at)'), 'at_'.$house);
            }

            $row = $query->first();

            foreach ($houses as $house) {
                if ($row->{'at_'.$house} !== null) {
                    $market = AuctionMarket::of($realm, $house);
                    $out[$market->key()] = ['market' => $market, 'taken_at' => (string) $row->{'at_'.$house}];
                }
            }

            $realm = $row->next_realm;
        }

        return self::ordered($out);
    }

    /**
     * newestScans() as the stored stats have it, which can lag (a failed rebuild) or outlive pruned scans.
     *
     * @return array<string, array{market: AuctionMarket, taken_at: string}>
     */
    public static function newestStats(User $user, string $game): array
    {
        $out = [];

        foreach (self::query($user, $game, MarketScope::All)->groupBy('realm', 'house')->selectRaw('realm, house, max(taken_at) as taken_at')->get() as $r) {
            $market = AuctionMarket::of($r->realm, $r->house);
            $out[$market->key()] = ['market' => $market, 'taken_at' => (string) $r->taken_at];
        }

        return self::ordered($out);
    }

    /**
     * @param  array<string, array{market: AuctionMarket, taken_at: string}>  $markets
     * @return array<string, array{market: AuctionMarket, taken_at: string}>
     */
    private static function ordered(array $markets): array
    {
        uasort($markets, fn (array $a, array $b): int => AuctionMarket::compare($a['market'], $b['market']));

        return $markets;
    }

    public static function ready(?object $stat): bool
    {
        return $stat !== null && $stat->days_of_data !== null && (int) $stat->days_of_data >= self::minDays();
    }

    /** A derived column as an int, or null while the item is still collecting data (or has no value). */
    public static function derived(?object $stat, string $column): ?int
    {
        return self::ready($stat) && ($stat->{$column} ?? null) !== null ? (int) $stat->{$column} : null;
    }

    /**
     * Every derived number of a stats row, each null while collecting data.
     *
     * @return array{recent: ?int, typical: ?int, hist60: ?int, sold: ?int} sold is units per day
     */
    public static function numbers(?object $stat): array
    {
        return [
            'recent' => self::derived($stat, 'recent'),
            'typical' => self::derived($stat, 'typical'),
            'hist60' => self::derived($stat, 'hist60'),
            'sold' => self::derived($stat, 'sold_per_day_est'),
        ];
    }
}
