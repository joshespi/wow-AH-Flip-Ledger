<?php

namespace App\Services;

use App\Support\AuctionMarket;
use App\Support\Bounds;
use Generator;

/**
 * What TsmParser extracts. Everything here is untrusted user input: names are raw (sanitize
 * with ItemName::sanitize before storing) and csv rows are plain string maps.
 */
final readonly class TsmData
{
    /** The only sale/buy source that is an auction house flip (vendor, trade and so on are ignored). */
    public const SOURCE_AUCTION = 'Auction';

    public const ORIGIN_TSM = 'tsm';

    public const ORIGIN_ADDON = 'addon';

    /**
     * An addon upload can carry up to 200,000 price records. This object holds the pipe-delimited
     * strings, and priceRecords() expands each one only as it is read.
     *
     * @param  array<string, string>  $names  base item id (`i:123`) => item name
     * @param  array<string, list<array<string, string>>>  $csv  section (`csvSales`) => rows; each row also has `realm`, and an addon log row `house` ('' = unknown)
     * @param  array<string, int>  $inventory  base item id => total quantity across characters and locations
     * @param  string  $origin  `tsm` (TradeSkillMaster.lua) or `addon` (the companion addon's own log)
     * @param  int|null  $takenAt  when the inventory snapshot was taken (epoch), when the file says
     * @param  string|null  $game  the game whose client wrote the file, when it says (the addon's `interface`; TSM files never do)
     * @param  int  $noRealm  addon log records dropped for having no realm
     * @param  int  $badRealm  addon log records dropped for a realm that is not a realm name
     * @param  list<string>  $priceRecords  pipe-delimited addon price records, "time|item|floor|qty|auctions" and, from a market's bucket, "|index" into $markets
     * @param  array<int, AuctionMarket>  $markets  by 1-based index in the file; an index not here is the unknown market
     */
    public function __construct(
        public array $names,
        public array $csv,
        public array $inventory,
        public string $origin = self::ORIGIN_TSM,
        public ?int $takenAt = null,
        public ?string $game = null,
        public int $noRealm = 0,
        public int $badRealm = 0,
        private array $priceRecords = [],
        private array $markets = [],
    ) {}

    /**
     * Realms the file's log rows name (TSM's realm scopes, the addon's normalized realm).
     *
     * @return list<string>
     */
    public function realms(): array
    {
        $realms = [];

        foreach ($this->csv as $rows) {
            foreach ($rows as $r) {
                if (($r['realm'] ?? '') !== '') {
                    $realms[Bounds::realm($r['realm'])] = true;
                }
            }
        }

        return array_keys($realms);
    }

    /**
     * @return list<array<string, string>>
     */
    public function rows(string $section): array
    {
        return $this->csv[$section] ?? [];
    }

    /** @return Generator<int, array<string, string>> `realm` and `house` are both '' for the unknown market */
    public function priceRecords(): Generator
    {
        $unknown = AuctionMarket::unknown();

        foreach ($this->priceRecords as $price) {
            $f = explode('|', $price);
            [$time, $item, $floor, $quantity, $auctions] = $f;
            $market = $this->markets[(int) ($f[5] ?? 0)] ?? $unknown;

            yield ['time' => $time, 'item' => $item, 'floor' => $floor, 'quantity' => $quantity, 'auctions' => $auctions, 'realm' => $market->realm, 'house' => $market->house];
        }
    }
}
