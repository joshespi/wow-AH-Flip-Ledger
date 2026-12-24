<?php

namespace Tests\Unit;

use App\Support\AuctionMarket;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AuctionMarketTest extends TestCase
{
    public function test_key_and_parse_round_trip(): void
    {
        foreach ([AuctionMarket::of('Area52', 'h'), AuctionMarket::of("Kel'Thuzad", 'n'), AuctionMarket::unknown()] as $m) {
            $this->assertTrue(AuctionMarket::parse($m->key())->is($m));
        }

        $this->assertSame('Area52|h', AuctionMarket::of('Area52', 'h')->key());
        $this->assertSame('|', AuctionMarket::unknown()->key());
    }

    /** @return array<string, array{mixed}> */
    public static function garbage(): array
    {
        return ['null' => [null], 'array' => [['Area52|h']], 'empty' => [''], 'no house' => ['Area52|'], 'no realm' => ['|h'], 'bad house' => ['Area52|x'],
            'extra' => ['Area52|h|h'], 'markup' => ['<b>|h'], 'long' => [str_repeat('a', 65).'|h'], 'newline' => ["Area52|h\n"], 'bad utf8' => ["\xff|h"]];
    }

    #[DataProvider('garbage')]
    public function test_parse_refuses_anything_else(mixed $value): void
    {
        $this->assertNull(AuctionMarket::parse($value));
    }

    public function test_half_a_market_is_unknown(): void
    {
        $this->assertFalse(AuctionMarket::of('Area52', '')->known());
        $this->assertSame('|', AuctionMarket::of('', 'h')->key());
        $this->assertSame('|', AuctionMarket::of('Area52', 'x')->key());
    }

    public function test_labels(): void
    {
        $this->assertSame('Area52 · Horde', AuctionMarket::of('Area52', 'h')->label());
        $this->assertSame('Unknown', AuctionMarket::unknown()->label());
    }

    public function test_numeric_names_are_not_numbers(): void
    {
        $this->assertFalse(AuctionMarket::of('10', 'h')->is(AuctionMarket::of('010', 'h')));
        $this->assertFalse(AuctionMarket::of('10', 'h')->in([AuctionMarket::of('010', 'h')]));
    }

    public function test_the_unknown_market_sorts_last(): void
    {
        $markets = [AuctionMarket::unknown(), AuctionMarket::of('B', 'a'), AuctionMarket::of('A', 'n'), AuctionMarket::of('A', 'a')];
        usort($markets, AuctionMarket::compare(...));

        $this->assertSame(['A|a', 'A|n', 'B|a', '|'], array_map(fn (AuctionMarket $m) => $m->key(), $markets));
    }

    public function test_realm_keys_ignore_case_and_accents_only(): void
    {
        $key = AuctionMarket::realmKey(...);

        $this->assertSame($key('Area52'), $key('AREA52'));
        $this->assertSame($key('Área52'), $key("A\u{301}rea52"));
        $this->assertSame($key('Área52'), $key('area52'));
        $this->assertSame($key('ГОРДУННИ'), $key('гордунни'));
        $this->assertNotSame($key('Area52'), $key('Area53'));
    }
}
