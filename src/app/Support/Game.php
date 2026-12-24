<?php

namespace App\Support;

use App\Support\Market\BlizzardMarket;
use App\Support\Market\MarketSource;
use App\Support\Market\ScanMarket;

/**
 * The WoW economies a user can have data for. Each is separate: Forever (`_forever_`) and Classic
 * (`_classic_`) rows never mix into the retail ledger. `ALL` is a view over every enabled game,
 * never stored. Which games a user sees is their `enabled_games` setting.
 */
final class Game
{
    public const RETAIL = 'retail';

    public const FOREVER = 'forever';

    public const CLASSIC = 'classic';

    public const ALL = 'all';

    /** In display order. */
    public const GAMES = [self::RETAIL, self::FOREVER, self::CLASSIC];

    /** The WoW install folder each game's files live in. */
    public const FOLDERS = [self::RETAIL => '_retail_', self::FOREVER => '_forever_', self::CLASSIC => '_classic_'];

    public static function valid(mixed $game): bool
    {
        return is_string($game) && in_array($game, self::GAMES, true);
    }

    /**
     * The valid games among $games, in display order; never empty (retail when none).
     *
     * @return list<string>
     */
    public static function normalize(array $games): array
    {
        $keep = array_values(array_filter(self::GAMES, fn (string $g) => in_array($g, $games, true)));

        return $keep === [] ? [self::RETAIL] : $keep;
    }

    public static function label(string $game): string
    {
        return match ($game) {
            self::FOREVER => __('Forever'),
            self::CLASSIC => __('Classic'),
            default => __('Retail'),
        };
    }

    /**
     * @param  list<string>  $games
     * @return array<string, string> game => label
     */
    public static function labels(array $games): array
    {
        return array_combine($games, array_map(self::label(...), $games));
    }

    /** The `<x-chip>` tone that marks the game: Retail gold, Forever teal, Classic violet. */
    public static function tone(string $game): string
    {
        return match ($game) {
            self::FOREVER => 'teal',
            self::CLASSIC => 'violet',
            default => 'indigo',
        };
    }

    /**
     * The game's line on a chart, matching tone(): a CSS colour token (tailwind.config.js, resolved per
     * theme in app.js) and a dash that tells the lines apart without colour.
     *
     * @return array{token: string, dash: list<int>|null}
     */
    public static function chart(string $game): array
    {
        return match ($game) {
            self::FOREVER => ['token' => '--chart-forever', 'dash' => [6, 4]],
            self::CLASSIC => ['token' => '--chart-classic', 'dash' => [2, 3]],
            default => ['token' => '--chart-accent', 'dash' => null],
        };
    }

    /**
     * @param  list<string>  $games
     * @return array<string, array{token: string, dash: list<int>|null}> game => chart()
     */
    public static function chartStyles(array $games): array
    {
        return array_combine($games, array_map(self::chart(...), $games));
    }

    /**
     * The legend names (each game and `total`) and line styles of a per-game chart.
     *
     * @param  list<string>  $games
     * @return array{labels: array<string, string>, styles: array<string, array{token: string, dash: list<int>|null}>}
     */
    public static function chartLines(array $games): array
    {
        return ['labels' => self::labels($games) + ['total' => __('Total')], 'styles' => self::chartStyles($games)];
    }

    /**
     * The nth auction house line (from 0) drawn beside the home market's on a price chart: a Chart.js
     * point shape and dash, no hue of its own. 20 combinations before one repeats.
     *
     * @return array{shape: string, dash: list<int>}
     */
    public static function marketLine(int $n): array
    {
        $shapes = ['rect', 'rectRot', 'star', 'crossRot', 'cross'];
        $dashes = [[8, 3], [2, 2], [8, 3, 2, 3], [12, 6]];

        return ['shape' => $shapes[$n % count($shapes)], 'dash' => $dashes[$n % count($dashes)]];
    }

    /**
     * Where the game's market data comes from: Blizzard's feed and the shared catalog (Retail), or
     * the user's own addon scans and names (the others).
     */
    public static function market(string $game): MarketSource
    {
        return $game === self::RETAIL ? new BlizzardMarket : new ScanMarket($game);
    }

    /**
     * The game a client's interface number (GetBuildInfo's 4th value) belongs to: six digits
     * retail, 160xx Forever (client 1.60), 10xxx-15xxx and 2xxxx-9xxxx the Classic flavours.
     * 16xxx-19xxx outside 160xx is null (a later Forever patch is likely there): an unknown
     * number never refuses a file, the realm guess decides instead.
     */
    public static function fromInterface(int $interface): ?string
    {
        return match (true) {
            $interface >= 100000 && $interface < 1000000 => self::RETAIL,
            $interface >= 16000 && $interface < 16100 => self::FOREVER,
            $interface >= 10000 && $interface < 16000, $interface >= 20000 && $interface < 100000 => self::CLASSIC,
            default => null,
        };
    }

    /** Prefix that keeps a non-retail row's dedupe key apart from an identical retail row's. */
    public static function keyPrefix(string $game): string
    {
        return $game === self::RETAIL ? '' : $game.':';
    }
}
