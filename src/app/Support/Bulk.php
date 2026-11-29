<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** Chunked bulk writes, so one statement never grows with the size of an upload or snapshot. */
final class Bulk
{
    public const CHUNK = 500;

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return int rows actually inserted (existing keys are ignored)
     */
    public static function insertOrIgnore(string $table, array $rows): int
    {
        $new = 0;

        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            $new += DB::table($table)->insertOrIgnore($chunk);
        }

        return $new;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $uniqueBy
     * @param  list<string>  $update  columns to overwrite when the key exists
     * @return int rows submitted
     */
    public static function upsert(string $table, array $rows, array $uniqueBy, array $update): int
    {
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            DB::table($table)->upsert($chunk, $uniqueBy, $update);
        }

        return count($rows);
    }

    /**
     * upsert() where a row replaces a stored one only when its $time column is newer, so an older
     * sample never overwrites a newer one (Samples). One statement per chunk, no read-back.
     *
     * @param  list<array<string, mixed>>  $rows  same keys in the same order; $time holds sortable `Y-m-d H:i:s` strings
     * @param  list<string>  $uniqueBy
     * @param  list<string>  $update  columns to overwrite, without $time
     */
    public static function upsertNewer(string $table, array $rows, array $uniqueBy, array $update, string $time): void
    {
        if ($rows === []) {
            return;
        }

        $g = DB::getQueryGrammar();
        $cols = array_keys($rows[0]);
        $t = $g->wrap($time);
        $tuple = '('.Sql::placeholders(count($cols)).')';
        $insert = 'insert into '.$g->wrapTable($table).' ('.$g->columnize($cols).') values ';

        if (DB::getDriverName() === 'sqlite') {
            $set = implode(', ', array_map(fn ($c) => $g->wrap($c).' = excluded.'.$g->wrap($c), [...$update, $time]));
            $tail = ' on conflict ('.$g->columnize($uniqueBy).") do update set {$set} where excluded.{$t} > {$g->wrapTable($table)}.{$t}";
        } else {
            // Assignments run left to right against the updated row, so $time goes last.
            $set = implode(', ', array_map(fn ($c) => ($w = $g->wrap($c))." = if(values({$t}) > {$t}, values({$w}), {$w})", $update));
            $tail = " on duplicate key update {$set}, {$t} = greatest({$t}, values({$t}))";
        }

        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            DB::statement($insert.implode(', ', array_fill(0, count($chunk), $tuple)).$tail,
                array_merge(...array_map(fn (array $r) => array_values($r), $chunk)));
        }
    }
}
