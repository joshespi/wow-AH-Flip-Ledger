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

    public function test_nothing_to_write_is_no_statement(): void
    {
        DB::enableQueryLog();

        $this->assertSame(0, Bulk::insertOrIgnore('items', []));
        $this->assertSame(0, Bulk::upsert('items', (fn () => yield from [])(), ['id'], ['name']));
        $this->assertSame(0, Bulk::upsertNewer('items', (fn () => yield from [])(), ['id'], ['name'], 'updated_at'));
        $this->assertSame([], DB::getQueryLog());
    }
}
