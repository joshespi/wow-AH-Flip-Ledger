<?php

namespace App\Support;

use Generator;
use Illuminate\Support\Facades\DB;

/** Chunked bulk writes, so one statement never grows with the size of an upload or snapshot. */
final class Bulk
{
    public const CHUNK = 500;

    /**
     * @param  iterable<array<string, mixed>>  $rows
     * @return int rows actually inserted (existing keys are ignored)
     */
    public static function insertOrIgnore(string $table, iterable $rows): int
    {
        $new = 0;

        foreach (self::chunks($rows) as $chunk) {
            $new += DB::table($table)->insertOrIgnore($chunk);
        }

        return $new;
    }

    /**
     * @param  iterable<array<string, mixed>>  $rows
     * @param  list<string>  $uniqueBy
     * @param  list<string>  $update  columns to overwrite when the key exists
     * @return int rows submitted
     */
    public static function upsert(string $table, iterable $rows, array $uniqueBy, array $update): int
    {
        $written = 0;

        foreach (self::chunks($rows) as $chunk) {
            DB::table($table)->upsert($chunk, $uniqueBy, $update);
            $written += count($chunk);
        }

        return $written;
    }

    /**
     * upsert() where a row replaces a stored one only when its $time column is newer, so an older
     * sample never overwrites a newer one (Samples). One statement per chunk, no read-back.
     *
     * @param  iterable<array<string, mixed>>  $rows  same keys in the same order; $time holds sortable `Y-m-d H:i:s` strings
     * @param  list<string>  $uniqueBy
     * @param  list<string>  $update  columns to overwrite, without $time
     * @param  (callable(list<array<string, mixed>>): void)|null  $changed  gets each chunk that inserted or
     *                                                                      replaced a row (unchanged chunks report 0 affected rows on both drivers)
     * @return int rows submitted
     */
    public static function upsertNewer(string $table, iterable $rows, array $uniqueBy, array $update, string $time, ?callable $changed = null): int
    {
        $written = 0;
        $g = DB::getQueryGrammar();
        $t = $g->wrap($time);

        if (DB::getDriverName() === 'sqlite') {
            $set = implode(', ', array_map(fn ($c) => $g->wrap($c).' = excluded.'.$g->wrap($c), [...$update, $time]));
            $tail = ' on conflict ('.$g->columnize($uniqueBy).") do update set {$set} where excluded.{$t} > {$g->wrapTable($table)}.{$t}";
        } else {
            // Assignments run left to right against the updated row, so $time goes last.
            $set = implode(', ', array_map(fn ($c) => ($w = $g->wrap($c))." = if(values({$t}) > {$t}, values({$w}), {$w})", $update));
            $tail = " on duplicate key update {$set}, {$t} = greatest({$t}, values({$t}))";
        }

        $prefix = $tuple = null;

        foreach (self::chunks($rows) as $chunk) {
            if ($prefix === null) {
                // Column set comes from the first row; rows share keys.
                $cols = array_keys($chunk[0]);
                $prefix = 'insert into '.$g->wrapTable($table).' ('.$g->columnize($cols).') values ';
                $tuple = '('.Sql::placeholders(count($cols)).')';
            }

            $affected = DB::affectingStatement($prefix.implode(', ', array_fill(0, count($chunk), $tuple)).$tail,
                array_merge(...array_map(fn (array $r) => array_values($r), $chunk)));
            $written += count($chunk);

            if ($changed !== null && $affected > 0) {
                $changed($chunk);
            }
        }

        return $written;
    }

    /**
     * Lists of at most CHUNK rows, keys dropped, without materializing a generator whole.
     *
     * @param  iterable<array<string, mixed>>  $rows
     * @return Generator<int, list<array<string, mixed>>>
     */
    private static function chunks(iterable $rows): Generator
    {
        $chunk = [];

        foreach ($rows as $row) {
            $chunk[] = $row;

            if (count($chunk) === self::CHUNK) {
                yield $chunk;
                $chunk = [];
            }
        }

        if ($chunk !== []) {
            yield $chunk;
        }
    }
}
