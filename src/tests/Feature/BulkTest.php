<?php

namespace Tests\Feature;

use App\Support\Bulk;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BulkTest extends TestCase
{
    use RefreshDatabase;

    private static function items(int $from, int $to, string $name): \Generator
    {
        foreach (range($from, $to) as $id) {
            yield "k{$id}" => ['id' => $id, 'name' => "{$name} {$id}", 'name_source' => 'tsm'];
        }
    }

    public function test_writes_a_generator_over_several_chunks(): void
    {
        $count = Bulk::CHUNK * 2 + 1;

        $this->assertSame($count, Bulk::insertOrIgnore('items', self::items(1, $count, 'Ore')));
        $this->assertSame(1, Bulk::insertOrIgnore('items', self::items($count, $count + 1, 'Ore')), 'existing keys are ignored');
        $this->assertSame($count + 1, DB::table('items')->count());

        $this->assertSame($count + 1, Bulk::upsert('items', self::items(1, $count + 1, 'Bar'), ['id'], ['name']));
        $this->assertSame('Bar '.($count + 1), DB::table('items')->where('id', $count + 1)->value('name'), 'the last chunk too');
        $this->assertSame(0, DB::table('items')->where('name', 'like', 'Ore%')->count());
    }

    private static function stamped(int $from, int $to, string $name, string $at): \Generator
    {
        foreach (self::items($from, $to, $name) as $row) {
            yield $row + ['updated_at' => $at];
        }
    }

    /** @return list<list<int>> ids of each chunk upsertNewer reported as changed */
    private static function changedIds(iterable $rows): array
    {
        $seen = [];
        Bulk::upsertNewer('items', $rows, ['id'], ['name'], 'updated_at', function (array $chunk) use (&$seen): void {
            $seen[] = array_column($chunk, 'id');
        });

        return $seen;
    }

    public function test_upsert_newer_reports_only_inserts_and_newer_replacements(): void
    {
        $noon = '2026-10-01 12:00:00';

        $this->assertSame([[1, 2]], self::changedIds(self::stamped(1, 2, 'Ore', $noon)), 'inserted');
        $this->assertSame([], self::changedIds(self::stamped(1, 2, 'Ore', $noon)), 'the same rows again');

        $this->assertSame([], self::changedIds(self::stamped(1, 2, 'Old', '2026-10-01 11:00:00')), 'an older sample');
        $this->assertSame(['Ore 1', 'Ore 2'], DB::table('items')->orderBy('id')->pluck('name')->all());
        $this->assertSame([$noon, $noon], DB::table('items')->orderBy('id')->pluck('updated_at')->all());

        $this->assertSame([[1]], self::changedIds(self::stamped(1, 1, 'Bar', '2026-10-01 13:00:00')), 'a newer sample');
        $this->assertSame(['Bar 1', 'Ore 2'], DB::table('items')->orderBy('id')->pluck('name')->all());
        $this->assertSame('2026-10-01 13:00:00', DB::table('items')->where('id', 1)->value('updated_at'));
    }

    public function test_upsert_newer_passes_only_the_chunks_that_changed(): void
    {
        $count = Bulk::CHUNK + 1;
        $noon = '2026-10-01 12:00:00';
        $later = '2026-10-01 13:00:00';

        $this->assertSame([range(1, Bulk::CHUNK), [$count]], self::changedIds(self::stamped(1, $count, 'Ore', $noon)));

        $rows = iterator_to_array(self::stamped(1, $count, 'Ore', $noon), false);
        $rows[$count - 1]['updated_at'] = $later;
        $this->assertSame([[$count]], self::changedIds($rows), 'only the second chunk');

        $rows[0]['updated_at'] = $later;
        $this->assertSame([range(1, Bulk::CHUNK)], self::changedIds($rows), 'only the first, passed whole');
    }

    public function test_nothing_to_write_is_no_statement(): void
    {
        DB::enableQueryLog();

        $this->assertSame(0, Bulk::insertOrIgnore('items', []));
        $this->assertSame(0, Bulk::upsert('items', (fn () => yield from [])(), ['id'], ['name']));
        $this->assertSame(0, Bulk::upsertNewer('items', (fn () => yield from [])(), ['id'], ['name'], 'updated_at'));
        $this->assertSame([], DB::getQueryLog());
    }
}
