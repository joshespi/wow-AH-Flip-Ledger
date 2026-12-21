<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\SeedsMarketData;
use Tests\TestCase;

class NullNonBlizzardItemNamesMigrationTest extends TestCase
{
    use RefreshDatabase, SeedsMarketData;

    public function test_it_nulls_tsm_names_and_keeps_blizzard_ones(): void
    {
        $this->seedItem(1, 'Old TSM Name', 'tsm');
        $this->seedItem(2, 'Blizzard Name', 'blizzard');
        $this->seedItem(3);

        (require database_path('migrations/2026_12_21_000001_null_non_blizzard_item_names.php'))->up();

        $row = fn (int $id) => (array) DB::table('items')->where('id', $id)->first(['name', 'name_source']);
        $this->assertSame(['name' => null, 'name_source' => 'none'], $row(1));
        $this->assertSame(['name' => 'Blizzard Name', 'name_source' => 'blizzard'], $row(2));
        $this->assertSame(['name' => null, 'name_source' => 'none'], $row(3));
    }
}
