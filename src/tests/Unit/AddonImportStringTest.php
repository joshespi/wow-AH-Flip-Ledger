<?php

namespace Tests\Unit;

use App\Support\AddonImportString;
use PHPUnit\Framework\TestCase;

class AddonImportStringTest extends TestCase
{
    /** Also addon/tests/fixtures/import.txt: the addon's parser reads this exact line. */
    public const GOLDEN = 'WFL1:retail:1764300000:1764290000:1764296400:0:15:1234567:-5000:900000:0:238371,40,45000,47369,54474,48000,47000,50000,24000,p,b,1;238365,7,1200,1264,1453,,,,,,,0;0,,1764289000,1764000000,1764200000,,,,,,,;-238371,,3,5,10000,1,1800000,1,,,,;-801,,2,2,40000,,,,,,,;-238365,,0,0,0,,8401,1,,,,;-238360,,0,0,0,1,,1,,,,:27b13e89';

    public static function feed(): array
    {
        return [
            'game' => 'retail', 'generated_at' => 1764300000, 'through' => 1764290000, 'prices_at' => 1764296400, 'prices_stale' => false, 'margin' => 15.0,
            'summary' => ['realized' => 1234567, 'unrealized' => -5000, 'stock_at_floor' => 900000], 'truncated' => false,
            'positions' => [
                ['item_id' => 238371, 'held' => 40, 'avg_cost' => 45000, 'break_even' => 47369, 'target_sell' => 54474, 'floor' => 48000, 'recent' => 47000, 'typical' => 50000, 'unrealized' => 24000, 'status' => 'profit', 'market' => 'below', 'stats_ready' => true],
                ['item_id' => 238365, 'held' => 7, 'avg_cost' => 1200, 'break_even' => 1264, 'target_sell' => 1453, 'floor' => null, 'recent' => null, 'typical' => null, 'unrealized' => null, 'status' => null, 'market' => null, 'stats_ready' => false],
            ],
            'expiries' => [
                ['item_id' => 238371, 'since' => 3, 'total' => 5, 'last_expired_at' => 1764280000, 'sold' => true],
                ['item_id' => 801, 'since' => 2, 'total' => 2, 'last_expired_at' => 1764250000, 'sold' => false],
            ],
            'saved_at' => 1764289000,
            'tsm_span' => [1764000000, 1764200000],
            'tracked' => [
                ['item_id' => 238371, 'cost' => 1800000, 'sold' => true],
                ['item_id' => 238365, 'cost' => 8401, 'sold' => false],
                ['item_id' => 238360, 'cost' => null, 'sold' => true],
            ],
        ];
    }

    /** The feed as it was before the meta entry and tracked items. */
    private static function expiriesOnly(): array
    {
        return ['saved_at' => null, 'tsm_span' => null, 'tracked' => []] + self::feed();
    }

    public function test_it_matches_the_golden_line(): void
    {
        $this->assertSame(self::GOLDEN, AddonImportString::encode(self::feed()));
    }

    public function test_the_checksum_covers_everything_before_it(): void
    {
        $s = AddonImportString::encode(self::feed());
        $cut = strrpos($s, ':');

        $this->assertSame(hash('adler32', substr($s, 0, $cut)), substr($s, $cut + 1));
    }

    public function test_nulls_are_empty_and_a_fractional_margin_keeps_its_decimals(): void
    {
        $feed = ['through' => null, 'prices_at' => null, 'margin' => 12.5, 'positions' => [], 'expiries' => [], 'summary' => ['realized' => 0, 'unrealized' => null, 'stock_at_floor' => null], 'prices_stale' => true, 'truncated' => true] + self::expiriesOnly();

        $this->assertStringStartsWith('WFL1:retail:1764300000:::1:12.5:0:::1::', AddonImportString::encode($feed));
    }

    public function test_expiries_follow_the_positions_as_negative_ids_with_twelve_fields(): void
    {
        $field = explode(':', AddonImportString::encode(self::expiriesOnly()))[11];
        $entries = explode(';', $field);

        $this->assertCount(4, $entries);
        $this->assertSame('-238371,,3,5,10000,1,,,,,,', $entries[2]);
        $this->assertSame('-801,,2,2,40000,,,,,,,', $entries[3]);
        foreach ($entries as $entry) {
            $this->assertCount(12, explode(',', $entry), 'the 1.2.0 parser needs 12 fields per entry');
        }
    }

    public function test_expiries_alone_fill_the_field(): void
    {
        $s = AddonImportString::encode(['positions' => []] + self::expiriesOnly());

        $this->assertStringContainsString(':0:-238371,,3,5,10000,1,,,,,,;-801,', $s);
    }

    public function test_meta_and_tracked_items_ride_in_twelve_field_entries(): void
    {
        $entries = explode(';', explode(':', AddonImportString::encode(self::feed()))[11]);

        $this->assertSame([
            '238371,40,45000,47369,54474,48000,47000,50000,24000,p,b,1',
            '238365,7,1200,1264,1453,,,,,,,0',
            '0,,1764289000,1764000000,1764200000,,,,,,,',
            '-238371,,3,5,10000,1,1800000,1,,,,',
            '-801,,2,2,40000,,,,,,,',
            '-238365,,0,0,0,,8401,1,,,,',
            '-238360,,0,0,0,1,,1,,,,',
        ], $entries);
        foreach ($entries as $entry) {
            $this->assertCount(12, explode(',', $entry), 'the 1.2.0 parser needs 12 fields per entry');
        }
    }

    public function test_meta_is_sent_with_either_time_alone(): void
    {
        $this->assertStringContainsString(';0,,1764289000,,,,,,,,,;', AddonImportString::encode(['tsm_span' => null] + self::feed()));
        $this->assertStringContainsString(';0,,,1764000000,1764200000,,,,,,,;', AddonImportString::encode(['saved_at' => null] + self::feed()));
    }

    public function test_without_a_through_no_item_entries_are_sent(): void
    {
        // 1.3.0 refuses an item entry when through is empty.
        $field = explode(':', AddonImportString::encode(['through' => null, 'expiries' => []] + self::feed()))[11];

        $this->assertStringNotContainsString('-', $field);
    }

    public function test_a_whole_margin_has_no_decimals(): void
    {
        $this->assertStringContainsString(':1764296400:0:0:1234567:', AddonImportString::encode(['margin' => 0.0] + self::feed()));
        $this->assertStringContainsString(':1764296400:0:100:1234567:', AddonImportString::encode(['margin' => 100.0] + self::feed()));
    }
}
