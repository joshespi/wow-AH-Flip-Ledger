<?php

namespace App\Services;

use App\Support\AuctionHouse;
use App\Support\AuctionMarket;
use App\Support\Bounds;
use App\Support\Game;
use App\Support\Utc;

/**
 * Reads WowFlipLedger.lua, the companion addon's own SavedVariables, into the same TsmData shape
 * TsmParser makes, so ingest treats both alike. The file is untrusted upload data: a line scanner
 * with anchored patterns, size, line and row caps.
 *
 * The addon writes one record per string ("kind|time|realm|item|qty|a|b", plus the auction house as
 * a last field when it is known), which WoW's serializer puts on its own line. Only the `events`,
 * `prices`, `markets`, `gold` and `inv` lists, the `last` time, the client's `interface` number
 * (which game wrote the file) and the learned item `names` are read; everything else in the file
 * (per-character snapshots) is skipped.
 */
class AddonParser
{
    public const HEADER = 'WowFlipLedgerDB = {';

    // WoW writes no indentation (older clients used tabs) and an optional "-- [n]" after array
    // entries; lines are trimmed and the nesting is tracked by braces instead.
    private const LAST = '/^\["last"\] = (\d{1,12}),$/D';

    private const INTERFACE = '/^\["interface"\] = (\d{1,7}),$/D';

    private const ENTRY = '/^"([^"\\\\]{1,200})",(?: -- \[\d+\])?$/D';

    private const INV = '/^(\d{1,9}):(\d{1,15})$/D';

    // Flat files store "time|item|floor|qty|auctions". Bucketed files key the same scan by
    // hour start and item id, with "secondsOffset|floor|qty|auctions" as the value. The hour key is
    // [hour] (unknown market) or ["hour|m"], m being the 1-based position in `markets`.
    private const PRICE = '/^\d{9,12}\|\d{1,9}\|\d{1,12}\|\d{1,12}\|\d{1,9}$/D';

    private const PRICE_HOUR = '/^\[(?:(\d{9,12})|"(\d{9,12})\|(\d{1,9})")\] = \{$/D';

    private const PRICE_ITEM = '/^\["(\d{1,9})"\] = "(\d{1,4})\|(\d{1,12})\|(\d{1,12})\|(\d{1,9})",$/D';

    private const MAX_PRICE_ROWS = 200_000;

    private const MAX_MARKETS = 1_000;

    // "time|copper": the day's total gold (see Inventory.lua).
    private const GOLD = '/^(\d{9,12})\|(\d{1,14})$/D';

    private const MAX_GOLD_ROWS = 1_000;

    // `["Rough Stone"] = {` then one id per line. Names with escapes or control characters are skipped.
    private const NAME_KEY = '/^\["([^"\\\\\p{C}|]{1,120})"\] = \{$/Du';

    private const NAME_ID = '/^(\d{1,9}),(?: -- \[\d+\])?$/D';

    private const MAX_NAMES = 50_000;

    private const REALM = AuctionMarket::REALM;

    public function __construct(
        private readonly int $maxBytes = TsmParser::MAX_BYTES,
        private readonly int $maxLines = TsmParser::MAX_LINES,
        private readonly int $maxRows = TsmParser::MAX_ROWS,
        private readonly int $maxPriceRows = self::MAX_PRICE_ROWS,
    ) {}

    public static function looksLike(string $contents): bool
    {
        return str_starts_with(ltrim(substr($contents, 0, 64), "\xEF\xBB\xBF \t\r\n"), self::HEADER);
    }

    /**
     * @throws TsmParseException
     */
    public function parse(string $contents): TsmData
    {
        if (strlen($contents) > $this->maxBytes) {
            throw new TsmParseException('That file is too large to be a WoW Flip Ledger data file.');
        }

        if (! self::looksLike($contents)) {
            throw new TsmParseException('That does not look like WowFlipLedger.lua (no WowFlipLedgerDB table).');
        }

        $csv = [];
        $inventory = [];
        $names = [];
        $nameKey = null;
        $last = null;
        $interface = null;
        $mode = null;
        $depth = 0;
        $rows = 0;
        $prices = [];
        $priceHour = null;
        $priceMarket = '';
        $markets = [];
        $marketIndex = 0;
        $goldRows = 0;
        $noRealm = 0;
        $badRealm = 0;
        foreach (LuaLines::of($contents, $this->maxLines, 'WoW Flip Ledger') as $line) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            // Depth is counted from lines that open a table ("... = {") or close one ("}").
            $opens = str_ends_with($line, '{');
            $closes = $line[0] === '}';

            if ($mode === 'prices' && $depth === 3) {
                if ($priceHour !== null && count($prices) < $this->maxPriceRows
                    && preg_match(self::PRICE_ITEM, $line, $p) && (int) $p[2] < Utc::HOUR) {
                    $prices[] = ($priceHour + (int) $p[2])."|{$p[1]}|{$p[3]}|{$p[4]}|{$p[5]}{$priceMarket}";
                }
            } elseif ($mode === 'names' && $depth === 3) {
                // The ids a learned name belongs to: "2835," under ["Rough Stone"] = {
                if (preg_match(self::NAME_ID, $line, $m) && $nameKey !== null && count($names) < self::MAX_NAMES) {
                    $id = (int) $m[1];
                    if (Bounds::validItemId($id)) {
                        $names['i:'.$id] = $nameKey;
                    }
                }
            } elseif ($mode !== null && $depth === 2) {
                if ($closes) {
                    $mode = null;
                } elseif ($mode === 'markets') {
                    // Every entry takes its position, valid or not: the price buckets count on it.
                    if (++$marketIndex <= self::MAX_MARKETS && preg_match(self::ENTRY, $line, $m)
                        && ($market = AuctionMarket::parse($m[1])) !== null) {
                        $markets[$marketIndex] = $market;
                    }
                } elseif ($mode === 'names') {
                    $nameKey = preg_match(self::NAME_KEY, $line, $m) ? $m[1] : null;
                } elseif ($mode === 'prices' && $opens) {
                    $hour = preg_match(self::PRICE_HOUR, $line, $m) ? (int) ($m[2] ?? $m[1]) : null;
                    $priceHour = $hour !== null && $hour % Utc::HOUR === 0 ? $hour : null;
                    // `markets` may come later in the file, so the index is resolved in priceRecords().
                    $priceMarket = isset($m[3]) ? '|'.$m[3] : '';
                } elseif (preg_match(self::ENTRY, $line, $m)) {
                    if ($mode === 'prices') {
                        if (count($prices) < $this->maxPriceRows && preg_match(self::PRICE, $m[1])) {
                            $prices[] = $m[1];
                        }
                    } elseif ($mode === 'gold') {
                        if (preg_match(self::GOLD, $m[1], $g) && ++$goldRows <= self::MAX_GOLD_ROWS) {
                            $csv['csvGold'][] = ['time' => $g[1], 'copper' => $g[2]];
                        }
                    } elseif ($mode === 'inv') {
                        if (preg_match(self::INV, $m[1], $i)) {
                            $inventory['i:'.$i[1]] = ($inventory['i:'.$i[1]] ?? 0) + (int) $i[2];
                        }
                    } elseif (($row = $this->event($m[1], byName: $mode === 'unresolved', noRealm: $noRealm, badRealm: $badRealm)) !== null) {
                        if (++$rows > $this->maxRows) {
                            throw new TsmParseException('That file has too many log entries to be a WoW Flip Ledger data file.');
                        }

                        $csv[$row[0]][] = $row[1];
                    }
                }

            } elseif ($depth === 1) {
                if ($line === '["events"] = {') {
                    $mode = 'events';
                } elseif ($line === '["unresolved"] = {') {
                    $mode = 'unresolved';
                } elseif ($line === '["prices"] = {') {
                    $mode = 'prices';
                } elseif ($line === '["markets"] = {') {
                    $mode = 'markets';
                } elseif ($line === '["gold"] = {') {
                    $mode = 'gold';
                } elseif ($line === '["inv"] = {') {
                    $mode = 'inv';
                } elseif ($line === '["names"] = {') {
                    $mode = 'names';
                    $nameKey = null;
                } elseif (preg_match(self::LAST, $line, $m)) {
                    $last = (int) $m[1];
                } elseif (preg_match(self::INTERFACE, $line, $m)) {
                    $interface = (int) $m[1];
                }
            }

            if ($opens) {
                $depth++;
            } elseif ($closes) {
                $depth--;
            }
        }

        // When the addon last saved (logout or /reload): the inventory snapshot is as of then.
        return new TsmData(
            $names, $csv, $inventory,
            origin: TsmData::ORIGIN_ADDON,
            takenAt: $last !== null && Bounds::plausibleTime($last) ? $last : null,
            game: $interface === null ? null : Game::fromInterface($interface),
            noRealm: $noRealm,
            badRealm: $badRealm,
            priceRecords: $prices,
            markets: $markets,
        );
    }

    /**
     * One record as [csv section, row of strings], or null when it is not a valid record. Rows use
     * TSM's csv field names so ingest's validation is shared. `price` is per unit.
     *
     * $byName: a sale the addon could not put an id on, with the item name in place of the id.
     * Ingest matches the name against the item catalog and skips it if that is not exact.
     *
     * @return array{0: string, 1: array<string, string>}|null
     */
    private function event(string $record, bool $byName, int &$noRealm, int &$badRealm): ?array
    {
        $f = explode('|', $record);
        $kind = $f[0];

        if ($byName && ($kind !== 'sale' || ! preg_match('/^[^\p{C}|]{1,100}$/Du', $f[3] ?? ''))) {
            return null;
        }

        $want = match ($kind) {
            'expired', 'cancelled' => 5,
            'buy', 'deposit' => 6,
            'sale' => 7,
            default => null,
        };

        if ($want === null) {
            return null;
        }

        // The house is one field past the kind's own width; the addon leaves it out when unknown.
        $house = count($f) === $want + 1 ? $f[$want] : AuctionHouse::UNKNOWN;

        if (count($f) !== $want && ! AuctionHouse::valid($house)) {
            return null;
        }

        if ($f[2] === '') {
            $noRealm++;

            return null;
        }
        if (! preg_match(self::REALM, $f[2])) {
            $badRealm++;

            return null;
        }

        $time = Bounds::count($f[1]);
        $item = $byName ? 1 : Bounds::count($f[3], Bounds::MAX_ITEM_ID);
        $qty = Bounds::count($f[4], Bounds::MAX_QTY);

        if ($time === null || $item === null || $qty === null || $qty < 1) {
            return null;
        }

        $row = ['realm' => $f[2], 'house' => $house, 'itemString' => $byName ? '' : 'i:'.$item, 'quantity' => (string) $qty, 'time' => (string) $time]
            + ($byName ? ['itemName' => $f[3]] : []);

        if ($kind === 'buy') {
            $total = Bounds::count($f[5], Bounds::MAX_COST);

            return $total === null ? null : ['csvBuys', $row + ['source' => TsmData::SOURCE_AUCTION, 'price' => (string) intdiv($total, $qty), 'total' => (string) $total]];
        }

        if ($kind === 'sale') {
            $gross = Bounds::count($f[5], Bounds::MAX_COST);
            $cut = Bounds::count($f[6], Bounds::MAX_COST);
            $net = $gross === null || $cut === null ? null : $gross - $cut;

            return $net === null || $net < 1 ? null : ['csvSales', $row + ['source' => TsmData::SOURCE_AUCTION, 'price' => (string) intdiv($net, $qty)]];
        }

        if ($kind === 'deposit') {
            $lost = Bounds::count($f[5], Bounds::MAX_COST);

            return $lost === null || $lost < 1 ? null : ['csvDeposits', $row + ['deposit' => (string) $lost]];
        }

        return [$kind === 'expired' ? 'csvExpired' : 'csvCancelled', $row];
    }
}
