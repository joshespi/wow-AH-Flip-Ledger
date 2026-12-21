<?php

namespace App\Support;

use App\Models\User;
use App\Services\IngestService;
use App\Services\ReconcileService;
use App\Services\TsmData;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * "TSM wins where it has data": the stretch a user's TSM uploads have covered, per game
 * (`tsm_spans`). Addon rows inside it are not stored; widening it drops the addon rows it now
 * covers. Ingest and undo go through here only.
 *
 * The WoW account is not read: only the removed uploader sent one, and every upload since is
 * UNKNOWN. Older span rows keep their `account` value but cover every account's addon rows, and a
 * game's spans are read together. Writes store UNKNOWN.
 */
final class TsmSpan
{
    public const UNKNOWN = '';

    /** @return array{0: string, 1: string}|null [from, to] database times, the hull of all the game's span rows, or null */
    public static function get(User $user, string $game): ?array
    {
        $r = self::bounds(DB::table('tsm_spans')->ownedBy($user)->inGame($game), 'from', 'to');

        return $r->lo === null ? null : [$r->lo, $r->hi];
    }

    /**
     * Every span row of the game (they may be disjoint, so none is merged).
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function covering(User $user, string $game): array
    {
        return DB::table('tsm_spans')->ownedBy($user)->inGame($game)
            ->get(['from', 'to'])->map(fn ($r) => [$r->from, $r->to])->all();
    }

    /** @param  list<array{0: string, 1: string}>  $spans */
    public static function covers(array $spans, string $time): bool
    {
        foreach ($spans as [$from, $to]) {
            if ($time >= $from && $time <= $to) {
                return true;
            }
        }

        return false;
    }

    /**
     * Records a TSM upload's span and drops the addon rows that now fall inside it.
     *
     * @return int addon rows removed
     */
    public static function widen(User $user, string $game, string $from, string $to): int
    {
        $old = self::get($user, $game);
        [$from, $to] = $old === null ? [$from, $to] : [min($old[0], $from), max($old[1], $to)];

        if ($old === [$from, $to]) {
            return 0;
        }

        DB::table('tsm_spans')->upsert(
            [['user_id' => $user->id, 'game' => $game, 'account' => self::UNKNOWN, 'from' => $from, 'to' => $to]],
            ['user_id', 'game', 'account'], ['from', 'to'],
        );

        // Rows of every account; the whole span, as old rows may leave a gap inside the hull.
        $addonIn = fn (string $table) => DB::table($table)->ownedBy($user)->inGame($game)
            ->where('origin', TsmData::ORIGIN_ADDON)
            ->whereBetween(IngestService::LOG_TABLES[$table], [$from, $to]);

        self::carryIgnored($user, $game, $addonIn('tsm_buy_candidates'));

        $removed = 0;

        foreach (array_keys(IngestService::LOG_TABLES) as $table) {
            $removed += $addonIn($table)->delete();
        }

        return $removed;
    }

    /**
     * An addon buy the user ignored is about to be replaced by TSM's record of the same buy: the
     * nearest pending TSM candidate (same item and qty, within ReconcileService::WINDOW) takes
     * the ignore, so it does not come back. Accepted buys need nothing: their trade hides the twin.
     */
    private static function carryIgnored(User $user, string $game, Builder $addonBuys): void
    {
        foreach ($addonBuys->where('status', ReconcileService::IGNORED)->get(['item_id', 'qty', 'at']) as $c) {
            $at = Utc::ts($c->at);

            $twin = DB::table('tsm_buy_candidates')->ownedBy($user)->inGame($game)
                ->where('origin', TsmData::ORIGIN_TSM)->where('status', ReconcileService::PENDING)
                ->where('item_id', $c->item_id)->where('qty', $c->qty)
                ->whereBetween('at', [Utc::sql($at - ReconcileService::WINDOW), Utc::sql($at + ReconcileService::WINDOW)])
                ->get(['id', 'at'])
                ->sortBy(fn ($t) => abs(Utc::ts($t->at) - $at))
                ->first();

            if ($twin !== null) {
                DB::table('tsm_buy_candidates')->where('id', $twin->id)->update(['status' => ReconcileService::IGNORED]);
            }
        }
    }

    /**
     * Rebuilds the game's span from the TSM rows still stored (after an undo), as one UNKNOWN row.
     * None would let addon rows double-count older TSM data, and a span left wide would hide addon
     * rows the undone upload's widening deleted. It ends at the newest remaining TSM row, not a
     * file time; addon rows past it are kept on their next upload.
     */
    public static function rebuild(User $user, string $game): void
    {
        $span = null;

        foreach (IngestService::LOG_TABLES as $table => $column) {
            $r = self::bounds(DB::table($table)->ownedBy($user)->inGame($game)->where('origin', TsmData::ORIGIN_TSM), $column, $column);

            if ($r->lo !== null) {
                $span = $span === null ? [$r->lo, $r->hi] : [min($span[0], $r->lo), max($span[1], $r->hi)];
            }
        }

        DB::table('tsm_spans')->ownedBy($user)->inGame($game)->delete();

        if ($span !== null) {
            DB::table('tsm_spans')->insert(['user_id' => $user->id, 'game' => $game, 'account' => self::UNKNOWN, 'from' => $span[0], 'to' => $span[1]]);
        }
    }

    /** min($lo) as `lo` and max($hi) as `hi` in one query (both null without rows). */
    private static function bounds(Builder $query, string $lo, string $hi): object
    {
        $g = $query->getGrammar();

        return $query->selectRaw('min('.$g->wrap($lo).') as lo, max('.$g->wrap($hi).') as hi')->first();
    }
}
