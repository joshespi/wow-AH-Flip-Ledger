<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AddonParser;
use App\Services\DataExportService;
use App\Services\GoldService;
use App\Services\TradesService;
use App\Services\UploadService;
use App\Support\Bounds;
use App\Support\Game;
use App\Support\Utc;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AddonFile;
use Tests\Support\IngestsFiles;
use Tests\TestCase;

/** Gold over time: the addon's daily totals, stored per day and charted on the dashboard. */
class GoldTest extends TestCase
{
    use IngestsFiles;
    use RefreshDatabase;

    private const G = 10_000;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['enabled_games' => 'retail,forever']);
    }

    private function sample(int $days, int $gold, int $seconds = 3600): string
    {
        return (self::T + $days * self::DAY + $seconds).'|'.($gold * self::G);
    }

    /** @return array<string, int> day => copper */
    private function stored(string $game = Game::RETAIL): array
    {
        return DB::table('gold_days')->where('game', $game)->orderBy('day')->pluck('copper', 'day')
            ->mapWithKeys(fn ($c, $d) => [Utc::dayOf($d) => (int) $c])->all();
    }

    private function sale(): string
    {
        return AddonFile::sale(self::T, 238371, 50, 2000000);
    }

    /** A held position, so the dashboard has a ledger to show. */
    private function holding(string $game = Game::RETAIL): void
    {
        app(TradesService::class)->add($this->user, 238371, 10, 50_000, self::T - self::DAY, null, game: $game);
    }

    public function test_the_parser_reads_the_gold_list_and_skips_bad_lines(): void
    {
        $data = app(AddonParser::class)->parse(AddonFile::make(gold: [$this->sample(0, 5), 'junk', '12|3', $this->sample(1, 6)]));

        $this->assertSame([
            ['time' => (string) (self::T + 3600), 'copper' => (string) (5 * self::G)],
            ['time' => (string) (self::T + self::DAY + 3600), 'copper' => (string) (6 * self::G)],
        ], $data->rows('csvGold'));
        $this->assertSame([], app(AddonParser::class)->parse(AddonFile::make(legacy: true))->rows('csvGold'));
        $this->assertSame(2, count(app(AddonParser::class)->parse(AddonFile::make(legacy: true, gold: [$this->sample(0, 5), $this->sample(1, 6)]))->rows('csvGold')));
    }

    public function test_the_parser_caps_gold_rows(): void
    {
        $rows = array_map(fn (int $i) => $this->sample($i, 1), range(0, 1000));

        $this->assertCount(1000, app(AddonParser::class)->parse(AddonFile::make(gold: $rows))->rows('csvGold'));
    }

    public function test_one_total_per_day_and_the_newest_sample_wins(): void
    {
        $upload = $this->addon([], gold: [$this->sample(0, 100, 60), $this->sample(0, 120, 7200), $this->sample(2, 90)]);

        $this->assertSame([Utc::day(self::T) => 120 * self::G, Utc::day(self::T + 2 * self::DAY) => 90 * self::G], $this->stored());
        $this->assertSame(2, $upload->counts['gold']);
    }

    public function test_the_first_of_two_samples_at_the_same_time_wins(): void
    {
        $this->addon([], gold: [$this->sample(0, 100, 60), $this->sample(0, 120, 60)]);

        $this->assertSame([Utc::day(self::T) => 100 * self::G], $this->stored());
    }

    public function test_an_older_upload_does_not_overwrite_a_newer_total(): void
    {
        $this->addon([], gold: [$this->sample(0, 120, 7200)]);
        $this->addon([], gold: [$this->sample(0, 100, 60), $this->sample(1, 50)]);
        $this->addon([], gold: [$this->sample(1, 55, 7200)]);

        $this->assertSame([Utc::day(self::T) => 120 * self::G, Utc::day(self::T + self::DAY) => 55 * self::G], $this->stored());
    }

    public function test_future_times_and_impossible_amounts_are_dropped(): void
    {
        $now = time();
        app(GoldService::class)->store($this->user, Game::RETAIL, [
            ['time' => (string) ($now + 2 * Utc::HOUR), 'copper' => '1'],
            ['time' => (string) $now, 'copper' => (string) (Bounds::MAX_GOLD + 1)],
            ['time' => (string) ($now - Utc::DAY), 'copper' => '7'],
        ]);

        $this->assertSame([Utc::day($now - Utc::DAY) => 7], $this->stored());
    }

    public function test_a_total_of_zero_is_not_a_reading(): void
    {
        $this->addon([], gold: [$this->sample(0, 100, 60), $this->sample(0, 0, 7200), $this->sample(1, 0)]);

        $this->assertSame([Utc::day(self::T) => 100 * self::G], $this->stored());

        // One stored before zeros were skipped stays off the chart.
        DB::table('gold_days')->insert([
            'user_id' => $this->user->id, 'game' => Game::RETAIL, 'day' => Utc::day(self::T + 2 * self::DAY),
            'copper' => 0, 'at' => Utc::sql(self::T + 2 * self::DAY),
        ]);
        $card = app(GoldService::class)->chart($this->user, [Game::RETAIL]);

        $this->assertSame([100 * self::G], $card['chart']['total']);
        $this->assertSame(100 * self::G, $card['latest']['copper']);
        $this->assertSame([100 * self::G], GoldService::readings($this->user)->pluck('copper')->map(intval(...))->all(), 'nor in the export');
    }

    public function test_games_are_kept_apart_and_undo_leaves_gold(): void
    {
        $this->addon([$this->sale()], gold: [$this->sample(0, 10)]);
        $forever = $this->addon([$this->sale()], game: Game::FOREVER, gold: [$this->sample(0, 3)]);

        app(UploadService::class)->undo($this->user, $forever->id, false);

        $this->assertSame([Utc::day(self::T) => 10 * self::G], $this->stored());
        $this->assertSame([Utc::day(self::T) => 3 * self::G], $this->stored(Game::FOREVER));
    }

    public function test_the_chart_carries_each_game_forward_and_sums_the_total(): void
    {
        $gold = app(GoldService::class);
        $gold->store($this->user, Game::RETAIL, [['time' => (string) (self::T + 60), 'copper' => '100'], ['time' => (string) (self::T + 2 * self::DAY), 'copper' => '150']]);
        $gold->store($this->user, Game::FOREVER, [['time' => (string) (self::T + self::DAY), 'copper' => '10']]);

        $card = $gold->chart($this->user, [Game::RETAIL, Game::FOREVER], stock: 5);
        $chart = $card['chart'];

        // The points are sent once; ranges only say where they start.
        $this->assertSame([Utc::day(self::T), Utc::day(self::T + self::DAY), Utc::day(self::T + 2 * self::DAY)], $chart['days']);
        $this->assertSame([100, 100, 150], $chart['series'][Game::RETAIL]);
        $this->assertSame([null, 10, 10], $chart['series'][Game::FOREVER]);
        $this->assertSame([100, 110, 160], $chart['total']);
        $this->assertSame(['from' => 0, 'year' => true, 'change' => 60], $chart['ranges']['all']);
        $this->assertSame(['from' => 0, 'year' => false, 'change' => 60], $chart['ranges']['month']);
        $this->assertSame(['label' => '30 days', 'value' => 60, 'lines' => []], $card['buttons']['month']);
        // As of the stalest game's newest sample (Forever's); net worth adds the stock.
        $this->assertSame(['copper' => 160, 'net_worth' => 165, 'at' => Utc::sql(self::T + self::DAY)], $card['latest']);

        // Ranges end at the newest day, not today: 40 days on, the month holds only that day.
        $gold->store($this->user, Game::RETAIL, [['time' => (string) (self::T + 40 * self::DAY), 'copper' => '170']]);
        $later = $gold->chart($this->user, [Game::RETAIL])['chart'];
        $this->assertSame([], $later['series'], 'one game: the total is its line');
        $this->assertSame(2, $later['ranges']['month']['from'], 'Retail alone has days 0, 2 and 40');
        $this->assertSame([170], array_slice($later['total'], $later['ranges']['month']['from']));
        $this->assertNull($later['ranges']['month']['change']);
        $this->assertSame(70, $later['ranges']['all']['change']);
    }

    public function test_the_dashboard_shows_gold_and_net_worth(): void
    {
        $this->user->forceFill(['enabled_games' => 'retail'])->save();
        $this->holding();
        $this->addon([], gold: [$this->sample(0, 1234)]);

        $this->actingAs($this->user)->get('/dashboard')->assertOk()
            ->assertSee('Gold over time')
            ->assertSee('1,234g')
            ->assertSee('Net worth')
            ->assertSee('goldChart', false);
    }

    public function test_the_dashboard_explains_how_to_start_tracking(): void
    {
        $this->user->forceFill(['enabled_games' => 'retail'])->save();
        $this->holding();

        $this->actingAs($this->user)->get('/dashboard')->assertOk()
            ->assertSee('addon 1.2.0 or later')
            ->assertDontSee('goldChart', false);
    }

    public function test_an_empty_ledger_skips_the_gold_card(): void
    {
        $this->user->forceFill(['enabled_games' => 'retail'])->save();
        $this->addon([], gold: [$this->sample(0, 10)]);

        $this->actingAs($this->user)->get('/dashboard')->assertOk()
            ->assertSee('Your ledger is empty')
            ->assertDontSee('Gold over time');
    }

    public function test_all_view_net_worth_counts_every_games_stock(): void
    {
        $this->holding();
        $this->holding(Game::FOREVER);
        $this->addon([], gold: [$this->sample(0, 10)]);
        $this->addon([], game: Game::FOREVER, gold: [$this->sample(0, 3)]);
        $this->user->forceFill(['game_view' => 'all'])->save();

        // Gold 13g; neither game's stock has a price, so each counts at cost (5g).
        $this->actingAs($this->user)->get('/dashboard')->assertOk()
            ->assertSee('Net worth')
            ->assertSee('23g');
    }

    public function test_the_all_view_charts_every_game(): void
    {
        $this->holding();
        $this->addon([], gold: [$this->sample(0, 10)]);
        $this->addon([], game: Game::FOREVER, gold: [$this->sample(0, 3)]);
        $this->user->forceFill(['game_view' => 'all'])->save();

        $this->actingAs($this->user)->get('/dashboard')->assertOk()
            ->assertSee('Gold over time')
            ->assertSee('13g');
    }

    public function test_gold_is_exported_and_deleted_with_the_account(): void
    {
        $this->addon([], gold: [$this->sample(0, 10)]);
        $other = User::factory()->create();
        app(GoldService::class)->store($other, Game::RETAIL, [['time' => (string) self::T, 'copper' => '1']]);

        $zip = new \ZipArchive;
        $path = app(DataExportService::class)->build($this->user);
        $zip->open($path);
        $csv = $zip->getFromName('gold.csv');
        $readme = $zip->getFromName('README.txt');
        $zip->close();
        unlink($path);

        $lines = array_values(array_filter(explode("\n", str_replace("\r", '', $csv))));
        $this->assertSame('day,gold_copper,saved_at,game', $lines[0]);
        $this->assertCount(2, $lines, 'only this user\'s gold');
        $this->assertSame([Utc::day(self::T), (string) (10 * self::G)], array_slice(str_getcsv($lines[1]), 0, 2));
        $this->assertStringContainsString('gold.csv', $readme);

        $this->user->delete();

        $this->assertSame(1, DB::table('gold_days')->count());
    }
}
