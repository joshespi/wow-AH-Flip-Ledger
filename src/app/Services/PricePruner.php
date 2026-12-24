<?php

namespace App\Services;

use App\Support\Utc;
use Illuminate\Support\Facades\DB;

/**
 * Retention: hourly snapshots live for snapshot_days, after which only the daily rollup remains.
 * Any day about to lose its snapshots is rolled up first, so an outage of the hourly rollup can't
 * lose history.
 */
class PricePruner
{
    public function __construct(private readonly PriceRollup $rollup, private readonly ScanStatsService $scans) {}

    /**
     * @return array{snapshots: int, daily: int, runs: int, scans: int}
     */
    public function prune(): array
    {
        // Whole UTC days only: a half-pruned day would be rolled up again from what is left.
        $cutoff = Utc::dayStart(Utc::daysAgo((int) config('ledger.prices.snapshot_days')));

        $pending = DB::table('price_snapshots')->where('taken_at', '<', $cutoff)
            ->selectRaw('region, date(taken_at) as day')->distinct()->orderBy('day')->get();

        $snapshots = 0;

        // A region's day at a time, by primary key: one big delete could block the next fetch.
        foreach ($pending as $p) {
            $day = Utc::dayOf((string) $p->day);
            $this->rollup->rollupDay($p->region, $day);
            $snapshots += DB::table('price_snapshots')->where('region', $p->region)
                ->whereBetween('taken_at', [$day.' 00:00:00', $day.' 23:59:59'])->delete();
        }

        return [
            'snapshots' => $snapshots,
            'daily' => DB::table('price_daily')
                ->where('day', '<', Utc::day(Utc::daysAgo((int) config('ledger.prices.daily_days'))))->delete(),
            'scans' => $this->scans->prune((int) config('ledger.prices.scan_days')),
            'runs' => DB::table('fetch_runs')
                ->where('started_at', '<', Utc::sql(Utc::daysAgo((int) config('ledger.prices.fetch_run_days'))))->delete(),
        ];
    }
}
