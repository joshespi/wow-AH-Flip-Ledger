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
     * Retail, the user's own addon scans (scan_stats, the same columns) for the other games.
     *
     * @param  list<int>  $ids
     * @return array<int, object>
     */
    public static function forItems(User $user, string $game, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return self::query($user, $game)->whereIn('s.item_id', $ids)->get()->keyBy('item_id')->all();
    }

    /** Stats rows aliased `s` in the user's region: Blizzard's item_stats for Retail, the user's own scan_stats otherwise. */
    public static function query(User $user, string $game): Builder
    {
        $query = Game::hasMarket($game) ? DB::table('item_stats as s') : DB::table('scan_stats as s')->ownedBy($user, 's.user_id')->inGame($game, 's.game');

        return $query->where('s.region', $user->region);
    }

    /** The user's own hourly addon scans (scan_prices) for a game in their region. The only scope for that table. */
    public static function scans(User $user, string $game): Builder
    {
        return DB::table('scan_prices')->ownedBy($user)->inGame($game)->where('region', $user->region);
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
