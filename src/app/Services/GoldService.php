<?php

namespace App\Services;

use App\Models\User;
use App\Support\Bounds;
use App\Support\Bulk;
use App\Support\Game;
use App\Support\Samples;
use App\Support\Utc;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The user's gold over time: one total per UTC day per game, recorded by the addon. Not a ledger
 * row (no upload_id, not in IngestService::LOG_TABLES): undo leaves it, like price scans.
 */
class GoldService
{
    /** Chart ranges: days back (null = all), whether the day labels show the year, button label. */
    private const RANGES = [
        'month' => [30, false, '30 days'],
        'quarter' => [90, false, '90 days'],
        'year' => [365, true, '1 year'],
        'all' => [null, true, 'All time'],
    ];

    /** The user's stored days. Zeros stored before store() skipped them are no readings, so they stay out. */
    public static function readings(User $user): Builder
    {
        return DB::table('gold_days')->ownedBy($user)->where('copper', '>', 0);
    }

    /**
     * Stores an upload's daily totals. The newest sample of a day wins, here and against what an
     * earlier upload stored, so an older file cannot overwrite a newer total. A total of 0 is
     * skipped: addons up to 1.8.0 wrote it when the client no longer answered at logout.
     *
     * @param  list<array<string, string>>  $rows  the parser's rows: time, copper
     * @return int valid days in the file, written or not
     */
    public function store(User $user, string $game, array $rows, ?int $now = null): int
    {
        $newest = Samples::newest($rows, static function (array $r) use ($now): ?array {
            $time = Bounds::count($r['time'] ?? null);
            $copper = Bounds::count($r['copper'] ?? null, Bounds::MAX_GOLD);

            if ($time === null || ! $copper || ! Bounds::plausibleTime($time, Bounds::SAMPLE_CLOCK_SLACK, $now)) {
                return null;
            }

            $day = Utc::day($time);

            return [$day, [$time, $day, $copper]];
        }, static function (array $sample) use ($user, $game): array {
            [$time, $day, $copper] = $sample;

            return [
                'user_id' => $user->id, 'game' => $game, 'day' => $day, 'copper' => $copper, 'at' => Utc::sql($time),
            ];
        });

        return Bulk::upsertNewer('gold_days', $newest, ['user_id', 'game', 'day'], ['copper'], 'at');
    }

    /**
     * The dashboard's gold card. `chart` is the goldChart payload: the days (`Y-m-d`, UTC), the
     * total per day and, with two or more games, each game's gold per day (carried forward from its
     * last sample, null before its first); per range, the index of its first day, whether its
     * labels show the year, and the change over it (also in `buttons`). Ranges end at the newest
     * day, not today; `latest.at` is the oldest of the games' newest samples, and `net_worth` adds
     * $stock (the summary's net_worth_stock).
     *
     * @param  list<string>  $games
     * @return array{latest: array{copper: int, net_worth: int, at: string}|null, buttons: array<string, array{label: string, value: int|null, lines: list<array{string, int|null}>}>, chart: array{days: list<string>, series: array<string, list<int|null>>, total: list<int|null>, ranges: array<string, array{from: int, year: bool, change: int|null}>, games: list<string>, labels: array<string, string>, styles: array<string, mixed>}}
     */
    public function chart(User $user, array $games, int $stock = 0): array
    {
        $byGame = [];
        $days = [];
        $newestAt = [];

        $rows = self::readings($user)->inGame($games)->orderBy('day')->get(['game', 'day', 'copper', 'at']);

        foreach ($rows as $r) {
            $day = Utc::dayOf((string) $r->day);
            $byGame[$r->game][$day] = (int) $r->copper;
            $days[$day] = true;
            $newestAt[$r->game] = max($newestAt[$r->game] ?? '', (string) $r->at);
        }

        $days = array_keys($days);

        $last = [];
        $series = array_fill_keys($games, []);
        $total = [];

        foreach ($days as $day) {
            $sum = null;
            foreach ($games as $g) {
                $last[$g] = $byGame[$g][$day] ?? $last[$g] ?? null;
                $series[$g][] = $last[$g];
                $sum = $last[$g] === null ? $sum : ($sum ?? 0) + $last[$g];
            }
            $total[] = $sum;
        }

        $ranges = [];
        $buttons = [];
        $end = $days === [] ? null : Utc::ts(end($days));

        foreach (self::RANGES as $key => [$span, $year, $label]) {
            $cut = $span === null || $end === null ? '' : Utc::day(Utc::daysAgo($span - 1, $end));
            $from = count(array_filter($days, fn (string $d) => $d < $cut));
            $t = array_slice($total, $from);

            $ranges[$key] = ['from' => $from, 'year' => $year, 'change' => count($t) < 2 ? null : end($t) - $t[0]];
            $buttons[$key] = ['label' => __($label), 'value' => $ranges[$key]['change'], 'lines' => []];
        }

        // Each game's newest total is carried forward to the last day, so the last total is the sum.
        $latest = $total === [] ? null : ['copper' => end($total), 'net_worth' => end($total) + $stock, 'at' => min($newestAt)];
        $lines = Game::chartLines($games);

        return ['latest' => $latest, 'buttons' => $buttons, 'chart' => [
            'days' => $days, 'series' => count($games) > 1 ? $series : [], 'total' => $total, 'ranges' => $ranges,
            'games' => $games, 'labels' => $lines['labels'] + ['gold' => __('Gold')], 'styles' => $lines['styles'],
        ]];
    }
}
