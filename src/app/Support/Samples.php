<?php

namespace App\Support;

use Generator;

/**
 * Picks the newest sample per bucket within an upload (gold per day, scans per item and hour).
 * Bulk::upsertNewer compares those winners with previously stored samples.
 */
final class Samples
{
    /**
     * The newest sample per bucket. $sample returns the bucket key and a tuple starting with time,
     * or null to skip the input. The first row wins ties. Build SQL rows only as Bulk needs them.
     *
     * @template T of array{0: int, ...}
     *
     * @param  iterable<array<string, string>>  $rows
     * @param  callable(array<string, string>): (array{string, T}|null)  $sample
     * @param  callable(T): array<string, mixed>  $toRow
     * @return Generator<int, array<string, mixed>>
     */
    public static function newest(iterable $rows, callable $sample, callable $toRow): Generator
    {
        $newest = [];

        foreach ($rows as $row) {
            $entry = $sample($row);

            if ($entry === null) {
                continue;
            }

            [$key, $value] = $entry;

            if (! isset($newest[$key]) || $newest[$key][0] < $value[0]) {
                $newest[$key] = $value;
            }
        }

        foreach ($newest as $value) {
            yield $toRow($value);
        }
    }
}
