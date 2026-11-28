<?php

namespace App\Support;

final class Sql
{
    /** `?,?,?` for an `in (...)` list of $n bindings. */
    public static function placeholders(int $n): string
    {
        return implode(',', array_fill(0, $n, '?'));
    }

    /**
     * A case-insensitive "contains" pattern for likeSql(), with LIKE wildcards in the input escaped. The
     * escape is `!`, not a backslash: SQLite has no default escape and MariaDB reads `'\'` as a quote escape.
     */
    public static function like(string $text): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($text)).'%';
    }

    /** `lower(col) like ? escape '!'`, the clause like()'s pattern binds to. */
    public static function likeSql(string $column): string
    {
        return "lower({$column}) like ? escape '!'";
    }
}
