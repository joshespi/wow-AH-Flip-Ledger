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
     * The newest sample per bucket, as rows to store. $sample returns [bucket key, time, row]
     * or null to skip the input. The first row wins ties.
     *
     * @param  iterable<array<string, string>>  $rows
     * @param  callable(array<string, string>): (array{string, int, array<string, mixed>}|null)  $sample
     * @return list<array<string, mixed>>
     */
    public static function newest(iterable $rows, callable $sample): array
    {
        $out = [];
        $times = [];

        foreach ($rows as $r) {
            $s = $sample($r);

            if ($s === null) {
                continue;
            }

            [$key, $time, $row] = $s;

            if (! isset($times[$key]) || $times[$key] < $time) {
                $times[$key] = $time;
                $out[$key] = $row;
            }
        }

        return array_values($out);
    }
}
