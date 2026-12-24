<?php

namespace Tests\Unit;

use App\Services\AddonParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AddonFile;

/** Price buckets per market ("hour|m") and the `markets` list they index. */
class AddonParserMarketsTest extends TestCase
{
    private const HOUR = AddonFile::T0 - AddonFile::T0 % 3600;

    /** @return list<array<string, string>> */
    private function prices(string $file, ?AddonParser $parser = null): array
    {
        return iterator_to_array(($parser ?? new AddonParser)->parse($file)->priceRecords(), false);
    }

    /** @return list<array{string, string}> [realm, house] of each price */
    private function markets(string $file): array
    {
        return array_map(fn (array $r) => [$r['realm'], $r['house']], $this->prices($file));
    }

    /** @return array<string, array{bool, bool}> */
    public static function layouts(): array
    {
        return ['markets first' => [true, false], 'markets last' => [false, false], 'legacy, markets last' => [false, true]];
    }

    #[DataProvider('layouts')]
    public function test_buckets_carry_their_market_wherever_the_list_is(bool $first, bool $legacy): void
    {
        $file = AddonFile::make(legacy: $legacy, markets: ['Area52|h', "Kel'Thuzad|n"], buckets: [
            self::HOUR.'|1' => [2770 => '5|100|20|3'],
            self::HOUR.'|2' => [2770 => '9|140|7|1'],
        ], marketsFirst: $first);

        $this->assertSame([
            ['time' => (string) (self::HOUR + 5), 'item' => '2770', 'floor' => '100', 'quantity' => '20', 'auctions' => '3', 'realm' => 'Area52', 'house' => 'h'],
            ['time' => (string) (self::HOUR + 9), 'item' => '2770', 'floor' => '140', 'quantity' => '7', 'auctions' => '1', 'realm' => "Kel'Thuzad", 'house' => 'n'],
        ], $this->prices($file));
    }

    public function test_flat_rows_and_bare_hours_are_the_unknown_market(): void
    {
        $file = AddonFile::make(prices: [AddonFile::T0.'|2770|100|20|3'], markets: ['Area52|h'], buckets: [self::HOUR => [2771 => '5|100|20|3']]);

        $this->assertSame([['', ''], ['', '']], $this->markets($file));
    }

    public function test_an_index_without_a_market_is_the_unknown_market(): void
    {
        $row = [2770 => '5|100|20|3'];
        $buckets = [self::HOUR.'|0' => $row, self::HOUR.'|2' => $row, self::HOUR.'|999999999' => $row];

        $this->assertSame([['', ''], ['', ''], ['', '']], $this->markets(AddonFile::make(markets: ['Area52|h'], buckets: $buckets)));
        $this->assertSame([['', ''], ['', ''], ['', '']], $this->markets(AddonFile::make(buckets: $buckets)), 'no list at all');
    }

    public function test_a_bucket_key_that_is_not_hour_and_index_is_skipped(): void
    {
        $row = [2770 => '5|100|20|3'];

        $this->assertSame([], $this->prices(AddonFile::make(markets: ['Area52|h'], buckets: [
            self::HOUR.'|x' => $row, self::HOUR.'|' => $row, self::HOUR.'|1|1' => $row, (self::HOUR + 1).'|1' => $row,
        ])));
    }

    public function test_a_malformed_market_keeps_its_position(): void
    {
        $bad = ['Area52', 'Area52|x', 'Area52|', '|h', 'Bad<Realm>|h', 'Area52|h|h', str_repeat('a', 65).'|h', 'Esc\"aped|h', ''];
        $buckets = [];
        foreach (range(1, count($bad) + 1) as $m) {
            $buckets[self::HOUR.'|'.$m] = [2770 => '5|100|20|3'];
        }

        $this->assertSame([...array_fill(0, count($bad), ['', '']), ['Area52', 'a']],
            $this->markets(AddonFile::make(markets: [...$bad, 'Area52|a'], buckets: $buckets)));
    }

    public function test_markets_past_the_cap_are_unknown(): void
    {
        $row = [2770 => '5|100|20|3'];

        $this->assertSame([['Area52', 'h'], ['', '']], $this->markets(AddonFile::make(
            markets: array_fill(0, 1001, 'Area52|h'), buckets: [self::HOUR.'|1000' => $row, self::HOUR.'|1001' => $row])));
    }

    public function test_the_row_cap_is_shared_by_every_market(): void
    {
        $rows = [1 => '5|100|20|3', 2 => '5|100|20|3'];
        $file = AddonFile::make(markets: ['Area52|a', 'Area52|h'], buckets: [self::HOUR.'|1' => $rows, self::HOUR.'|2' => $rows]);

        $this->assertCount(3, $this->prices($file, new AddonParser(maxPriceRows: 3)));
    }
}
