<?php

namespace Tests\Unit;

use App\Services\AddonParser;
use App\Services\TsmData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AddonFile;

/** Record widths, realm rules and the by-name (unresolved) records of the addon file. */
class AddonParserRecordShapeTest extends TestCase
{
    private const T = AddonFile::T0;

    private function parse(array $events, array $unresolved = []): TsmData
    {
        return (new AddonParser)->parse(AddonFile::make($events, unresolved: $unresolved));
    }

    /** @return array<string, array{string}> */
    public static function badWidths(): array
    {
        $t = self::T;

        return [
            'buy short' => ["buy|{$t}|Area52|100|1"],
            'buy long' => ["buy|{$t}|Area52|100|1|100|9"],
            'sale short' => ["sale|{$t}|Area52|100|1|2000"],
            'sale long' => ["sale|{$t}|Area52|100|1|2000|100|9"],
            'expired short' => ["expired|{$t}|Area52|100"],
            'expired long' => ["expired|{$t}|Area52|100|1|9"],
            'cancelled long' => ["cancelled|{$t}|Area52|100|1|9"],
            'deposit short' => ["deposit|{$t}|Area52|100|1"],
            'deposit long' => ["deposit|{$t}|Area52|100|1|50|9"],
        ];
    }

    #[DataProvider('badWidths')]
    public function test_a_record_of_the_wrong_width_is_dropped_whole(string $record): void
    {
        $data = $this->parse([$record]);

        foreach (['csvBuys', 'csvSales', 'csvExpired', 'csvCancelled', 'csvDeposits'] as $section) {
            $this->assertSame([], $data->rows($section), $section);
        }
        $this->assertSame([0, 0], [$data->noRealm, $data->badRealm], 'a bad width is not a realm problem');
    }

    public function test_every_kind_at_its_exact_width_is_kept(): void
    {
        $t = self::T;
        $data = $this->parse([
            "buy|{$t}|Area52|100|2|100",
            "sale|{$t}|Area52|100|2|2000|100",
            "expired|{$t}|Area52|100|2",
            "cancelled|{$t}|Area52|100|2",
            "deposit|{$t}|Area52|100|2|50",
        ]);

        $this->assertSame([1, 1, 1, 1, 1], array_map(fn ($s) => count($data->rows($s)), ['csvBuys', 'csvSales', 'csvExpired', 'csvCancelled', 'csvDeposits']));
        $this->assertSame('50', $data->rows('csvDeposits')[0]['deposit']);
    }

    public function test_a_zero_loss_deposit_and_a_zero_quantity_listing_are_dropped(): void
    {
        $t = self::T;
        $data = $this->parse(["deposit|{$t}|Area52|100|2|0", "expired|{$t}|Area52|100|0", "cancelled|{$t}|Area52|100|-1"]);

        $this->assertSame([], $data->rows('csvDeposits'));
        $this->assertSame([], $data->rows('csvExpired'));
        $this->assertSame([], $data->rows('csvCancelled'));
    }

    public function test_realm_length_limit_is_64(): void
    {
        $t = self::T;
        $ok = str_repeat('a', 64);
        $data = $this->parse([
            "expired|{$t}|{$ok}|100|1",
            'expired|'.($t + 1).'|'.$ok.'a|100|1',
            'expired|'.($t + 2).'||100|1',
            'expired|'.($t + 3).'|Pipe|Realm|100|1',
        ]);

        $this->assertCount(1, $data->rows('csvExpired'));
        $this->assertSame([1, 1], [$data->noRealm, $data->badRealm]);
    }

    public function test_a_bad_item_time_or_quantity_is_dropped_without_counting_a_realm_problem(): void
    {
        $t = self::T;
        $data = $this->parse([
            "buy|{$t}|Area52|100|99999999999|100",
            'buy|-5|Area52|100|1|100',
            "buy|{$t}|Area52|100|1|abc",
        ]);

        $this->assertSame([], $data->rows('csvBuys'));
        $this->assertSame([0, 0], [$data->noRealm, $data->badRealm]);
    }

    public function test_unresolved_records_must_be_sales_with_a_plain_name(): void
    {
        $t = self::T;
        $data = $this->parse([], [
            "sale|{$t}|Area52|Rough Stone|2|2000|100",
            "buy|{$t}|Area52|Rough Stone|2|2000",
            "sale|{$t}|Area52||2|2000|100",
            "sale|{$t}|Area52|".str_repeat('n', 101).'|2|2000|100',
            "sale|{$t}|Area52|Stone\x01|2|2000|100",
            "sale|{$t}||Rough Stone|2|2000|100",
        ]);

        $sales = $data->rows('csvSales');
        $this->assertCount(1, $sales);
        $this->assertSame(['Rough Stone', ''], [$sales[0]['itemName'], $sales[0]['itemString']]);
        $this->assertSame(1, $data->noRealm, 'an unresolved sale with no realm is counted too');
    }

    public function test_an_unresolved_name_of_exactly_100_characters_is_kept(): void
    {
        $name = str_repeat('n', 100);
        $data = $this->parse([], ['sale|'.self::T."|Area52|{$name}|1|2000|100"]);

        $this->assertSame($name, $data->rows('csvSales')[0]['itemName']);
    }
}
