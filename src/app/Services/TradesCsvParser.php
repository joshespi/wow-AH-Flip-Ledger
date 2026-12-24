<?php

namespace App\Services;

use App\Support\AuctionHouse;
use App\Support\ItemName;
use App\Support\Money;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

/**
 * Reads a trades CSV (`time,item,qty,cost,note,house`). `item` is `i:ID`, a bare item id (digits,
 * as in an item box) or an item name that matches exactly one id; `cost` is the lot total in gold text ("2730.82", "2,730g 82s").
 * `house` is an AuctionHouse code or label in any case, or empty for unknown.
 * Times without an offset are read in the given timezone.
 */
class TradesCsvParser
{
    /** `note` and `house` are optional. */
    private const REQUIRED = ['time', 'item', 'qty', 'cost'];

    /** AuctionHouse::label() in English: the file's words don't follow the site's language. */
    private const HOUSES = [
        'alliance' => AuctionHouse::ALLIANCE, 'horde' => AuctionHouse::HORDE, 'neutral' => AuctionHouse::NEUTRAL, 'unknown' => AuctionHouse::UNKNOWN,
    ];

    /** ISO 8601 date, optional time and optional offset. PHP's own parser would also take "now" or "+1 week". */
    private const ISO_TIME = '/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?)?(?:Z|[+-]\d{2}(?::?\d{2})?)?$/D';

    /**
     * @param  callable(list<string>): array<string, list<int>>  $names  lowercased name => the ids it could mean, given
     *                                                                   the names the file uses (ItemName::candidates())
     * @param  int  $maxRows  refused past this many rows, before the file is held whole
     * @return list<array{ts: int, item: string, qty: int, cost: int, note: string, house: string, line: int}>
     *
     * @throws InvalidArgumentException with the CSV line number in the message
     */
    public function parse(string $csv, callable $names, DateTimeZone $tz, int $maxRows = PHP_INT_MAX): array
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $csv);
        rewind($stream);

        $header = array_map(
            fn ($h) => strtolower(trim((string) $h)),
            (array) fgetcsv($stream, null, ',', '"', ''),
        );

        if ($missing = array_diff(self::REQUIRED, $header)) {
            throw new InvalidArgumentException('line 1: the first row must be a header with the columns time,item,qty,cost,note (missing: '.implode(', ', $missing).').');
        }

        // array_combine() below would silently keep only the last of two same-named columns.
        if ($repeated = array_unique(array_diff_assoc($header, array_unique($header)))) {
            throw new InvalidArgumentException('line 1: each column may appear only once (repeated: '.implode(', ', $repeated).').');
        }

        $rows = [];
        $line = 1;

        while (($f = fgetcsv($stream, null, ',', '"', '')) !== false) {
            $line++;

            if ($f === [null]) {
                continue;
            }

            if (count($rows) >= $maxRows) {
                throw new InvalidArgumentException('Too many rows. Import at most '.number_format($maxRows).' trades at a time.');
            }

            $rows[$line] = array_combine($header, array_pad(array_slice($f, 0, count($header)), count($header), ''));
        }

        fclose($stream);

        $used = array_map(fn (array $r) => trim($r['item'] ?? ''), $rows);
        $byName = $names(array_values(array_unique(array_filter($used, fn (string $i) => $i !== '' && ! str_starts_with($i, 'i:') && ! ctype_digit($i)))));
        $trades = [];

        foreach ($rows as $line => $row) {
            try {
                // The CSV line travels with the trade so later checks report it the same way.
                $trades[] = $this->row($row, $byName, $tz) + ['line' => $line];
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException("line {$line}: ".$e->getMessage(), previous: $e);
            }
        }

        return $trades;
    }

    /**
     * @param  array<string, string>  $row
     * @param  array<string, list<int>>  $byName
     * @return array{ts: int, item: string, qty: int, cost: int, note: string, house: string}
     */
    private function row(array $row, array $byName, DateTimeZone $tz): array
    {
        $item = trim($row['item'] ?? '');

        if (ctype_digit($item)) {
            $item = 'i:'.$item;
        } elseif (! str_starts_with($item, 'i:')) {
            $ids = $byName[mb_strtolower($item)] ?? [];

            if (count($ids) !== 1) {
                throw new InvalidArgumentException(sprintf('"%s" matches %d items, use i:ID', $item, count($ids)));
            }

            $item = 'i:'.$ids[0];
        }

        $qty = trim($row['qty'] ?? '');

        if (! ctype_digit($qty)) {
            throw new InvalidArgumentException("bad qty \"{$qty}\"");
        }

        $time = trim($row['time'] ?? '');

        try {
            if (! preg_match(self::ISO_TIME, $time)) {
                throw new InvalidArgumentException('not ISO');
            }

            $ts = (new DateTimeImmutable($time, $tz))->getTimestamp();
        } catch (Throwable) {
            throw new InvalidArgumentException("bad time \"{$time}\" (use 2026-10-12T10:51 or 2026-10-12T10:51-06:00)");
        }

        return [
            'ts' => $ts,
            'item' => ItemName::baseId($item),
            'qty' => (int) $qty,
            'cost' => Money::parseGold($row['cost'] ?? ''),
            'note' => trim($row['note'] ?? ''),
            'house' => self::house(trim($row['house'] ?? '')),
        ];
    }

    private static function house(string $text): string
    {
        $code = mb_strtolower($text);
        $code = self::HOUSES[$code] ?? $code;

        if (AuctionHouse::storable($code)) {
            return $code;
        }

        throw new InvalidArgumentException("bad house \"{$text}\" (use Alliance, Horde or Neutral, or leave it empty)");
    }
}
