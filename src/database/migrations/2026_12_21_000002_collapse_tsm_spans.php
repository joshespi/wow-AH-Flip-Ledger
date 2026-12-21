<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** TsmSpan::rebuild's tables (frozen here). */
    private const LOG_TABLES = ['tsm_sales' => 'sold_at', 'tsm_expired' => 'at', 'tsm_cancelled' => 'at', 'tsm_buy_candidates' => 'at'];

    /**
     * Old span rows could be per WoW account. Each (user, game) with more than one row, or a named
     * account, becomes one unnamed row derived from its TSM rows (TsmSpan::rebuild's rule); a gap
     * between old rows is now covered (addon rows already stored there stay: they have no TSM twin),
     * and the span can shrink to the newest TSM row. No TSM rows left: no span.
     */
    public function up(): void
    {
        $pairs = DB::table('tsm_spans')->groupBy('user_id', 'game')
            ->havingRaw("count(*) > 1 or max(account) <> ''")->get(['user_id', 'game']);

        foreach ($pairs as $p) {
            $span = null;

            foreach (self::LOG_TABLES as $table => $column) {
                $r = DB::table($table)->where('user_id', $p->user_id)->where('game', $p->game)->where('origin', 'tsm')
                    ->selectRaw("min(`$column`) as lo, max(`$column`) as hi")->first();

                if ($r->lo !== null) {
                    $span = $span === null ? [$r->lo, $r->hi] : [min($span[0], $r->lo), max($span[1], $r->hi)];
                }
            }

            DB::transaction(function () use ($p, $span) {
                DB::table('tsm_spans')->where('user_id', $p->user_id)->where('game', $p->game)->delete();

                if ($span !== null) {
                    DB::table('tsm_spans')->insert(['user_id' => $p->user_id, 'game' => $p->game, 'account' => '', 'from' => $span[0], 'to' => $span[1]]);
                }
            });
        }
    }

    public function down(): void
    {
        // The per-account rows are not recoverable.
    }
};
