<?php

namespace App\Support;

/**
 * "The newest sample of a bucket wins": used by stores that keep one row per period (gold per day,
 * scans per item and hour). Within an upload and against what an earlier upload stored, so an
 * older file can never replace a newer sample.
 */
final class Samples
{
    /**
     * The newest valid sample per bucket. $sample turns a parser row into [bucket key, sample time,
     * row to store], or null to skip it.
     *
     * @param  iterable<array<string, string>>  $rows
     * @param  callable(array<string, string>): (array{string, int, array<string, mixed>}|null)  $sample
     * @return array<string, array{int, array<string, mixed>}> bucket key => [time, row]
     */
    public static function newest(iterable $rows, callable $sample): array
    {
        $out = [];

        foreach ($rows as $r) {
            $s = $sample($r);

            if ($s === null) {
                continue;
            }

            [$key, $time, $row] = $s;

            if (! isset($out[$key]) || $out[$key][0] < $time) {
                $out[$key] = [$time, $row];
            }
        }

        return $out;
    }

    /**
     * The rows of newest(), for Bulk::upsertNewer(), which keeps a stored sample that is newer.
     *
     * @param  array<string, array{int, array<string, mixed>}>  $newest
     * @return list<array<string, mixed>>
     */
    public static function rows(array $newest): array
    {
        return array_column($newest, 1);
    }
}
