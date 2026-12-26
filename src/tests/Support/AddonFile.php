<?php

namespace Tests\Support;

/**
 * Builds WowFlipLedger.lua (the addon's SavedVariables) the way the retail client writes it: CRLF
 * line endings, no indentation, one string per line, other sections the parser must skip.
 * `$legacy` writes the older style instead (LF, tabs, a `-- [n]` comment after each entry).
 */
final class AddonFile
{
    public const T0 = TsmFile::T0;

    public const REALM = 'Area52';

    /** A buy record: `$total` copper for all `$qty`. */
    public static function buy(int $t, int $item, int $qty, int $total, string $realm = self::REALM, string $house = ''): string
    {
        return "buy|{$t}|{$realm}|{$item}|{$qty}|{$total}".self::house($house);
    }

    /** A sale record: `$gross` copper for all `$qty`, before the `$cut` (the AH's 5% by default). */
    public static function sale(int $t, int $item, int $qty, int $gross, ?int $cut = null, string $realm = self::REALM, string $house = ''): string
    {
        $cut ??= intdiv($gross, 20);

        return "sale|{$t}|{$realm}|{$item}|{$qty}|{$gross}|{$cut}".self::house($house);
    }

    /** The optional last field of a record: nothing when the house is unknown. */
    private static function house(string $house): string
    {
        return $house === '' ? '' : '|'.$house;
    }

    /**
     * @param  list<string>  $events  records, e.g. "sale|1790000000|Area52|238371|50|2000000|100000"
     * @param  list<string>  $inv  "item:qty"
     * @param  list<string>  $unresolved  sales waiting on an item name, "sale|time|realm|name|qty|gross|cut"
     * @param  list<string>  $prices  price scans, "time|item|floor|qty|auctions"
     * @param  list<string>  $gold  daily gold totals, "time|copper"
     * @param  list<string>  $markets  "realm|house", numbered from 1 by position
     * @param  array<int|string, array<int, string>>  $buckets  price scans per market: "hour|m" (or a bare hour, the unknown market) => item => "offset|floor|qty|auctions"
     * @param  bool  $marketsFirst  write `markets` before `prices` (Lua keeps no order)
     * @param  int|null  $interface  the client's interface number the addon stamps (120105 retail, 16001 Forever); null for files from before 0.2.1
     */
    public static function make(
        array $events = [],
        array $inv = [],
        ?int $last = self::T0 + 3600,
        bool $extras = true,
        array $unresolved = [],
        bool $legacy = false,
        ?int $interface = null,
        array $prices = [],
        array $gold = [],
        array $markets = [],
        array $buckets = [],
        bool $marketsFirst = true,
    ): string {
        $i = $legacy ? "\t" : '';
        $list = static function (string $key, array $items) use ($i, $legacy): array {
            $out = ["{$i}[\"{$key}\"] = {"];

            foreach ($items as $n => $e) {
                $out[] = "{$i}{$i}\"{$e}\",".($legacy ? ' -- ['.($n + 1).']' : '');
            }

            $out[] = "{$i}},";

            return $out;
        };

        $out = ['WowFlipLedgerDB = {'];

        if ($extras) {
            // Per-character snapshots, as the addon writes them: nested tables to be skipped.
            array_push($out, "{$i}[\"chars\"] = {", "{$i}{$i}[\"55605c9a\"] = {", "{$i}{$i}{$i}[\"bags\"] = {", "{$i}{$i}{$i}{$i}[238371] = 50,", "{$i}{$i}{$i}},", "{$i}{$i}},", "{$i}},");
            array_push($out, "{$i}[\"seenOrder\"] = {", "{$i}{$i}\"sale|Wyrmfish|2|166000#2989693\",", "{$i}},");
            // Last AH price per item (tooltip only, 1.1.0+): never read.
            array_push($out, "{$i}[\"ahSeen\"] = {", "{$i}{$i}[238371] = \"".(self::T0 + 60).'|412000",', "{$i}},");
        }

        if ($extras) {
            // The minimap button's place and visibility (1.9.0+): never read.
            array_push($out, "{$i}[\"minimapAngle\"] = 210,", "{$i}[\"minimapHidden\"] = true,");
        }

        array_push($out, ...$list('events', $events));

        if ($unresolved !== []) {
            array_push($out, ...$list('unresolved', $unresolved));
        }

        if ($markets !== [] && $marketsFirst) {
            array_push($out, ...$list('markets', $markets));
        }

        if ($prices !== [] || $buckets !== []) {
            $lines = $list('prices', $prices);
            $close = array_pop($lines);

            foreach ($buckets as $key => $rows) {
                $lines[] = "{$i}{$i}[".(is_int($key) ? $key : "\"{$key}\"").'] = {';

                foreach ($rows as $item => $row) {
                    $lines[] = "{$i}{$i}{$i}[\"{$item}\"] = \"{$row}\",";
                }

                $lines[] = "{$i}{$i}},";
            }

            array_push($out, ...[...$lines, $close]);
        }

        if ($markets !== [] && ! $marketsFirst) {
            array_push($out, ...$list('markets', $markets));
        }

        if ($gold !== []) {
            array_push($out, ...$list('gold', $gold));
        }

        array_push($out, ...$list('inv', $inv));

        if ($last !== null) {
            $out[] = "{$i}[\"last\"] = {$last},";
        }

        if ($extras) {
            array_push($out, "{$i}[\"names\"] = {", "{$i}{$i}[\"Wyrmfish\"] = {", "{$i}{$i}{$i}238371,", "{$i}{$i}},", "{$i}},");
        }

        if ($interface !== null) {
            $out[] = "{$i}[\"interface\"] = {$interface},";
        }

        $out[] = "{$i}[\"schema\"] = 1,";
        $out[] = '}';

        return implode($legacy ? "\n" : "\r\n", $out).($legacy ? "\n" : "\r\n");
    }
}
