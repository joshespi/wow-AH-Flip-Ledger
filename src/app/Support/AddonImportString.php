<?php

namespace App\Support;

/**
 * The addon feed as one line the player pastes into `/wfl import` (addons cannot fetch anything).
 *
 *   WFL1:game:generated_at:through:prices_at:stale:margin:realized:unrealized:stock_at_floor:truncated:positions:adler32
 *
 * Positions are `;`-separated, each `id,held,avg,break_even,target_sell,floor,recent,typical,unrealized,status,market,ready`
 * (status p/u, market b/a, ready 1/0). Empty means null. No names: the addon asks the client, so
 * nothing here can carry a chat escape. The checksum (hex Adler-32 of everything before it) refuses
 * a cut-off paste. The addon's parser (Core.lua `ns.parseImport`) must stay in step.
 */
final class AddonImportString
{
    public const PREFIX = 'WFL1';

    private const STATUS = ['profit' => 'p', 'underwater' => 'u'];

    private const MARKET = ['below' => 'b', 'above' => 'a'];

    /** @param  array<string, mixed>  $feed  AddonFeedService::forUser() */
    public static function encode(array $feed): string
    {
        $positions = array_map(fn (array $p): string => implode(',', [
            $p['item_id'],
            $p['held'],
            self::n($p['avg_cost']),
            self::n($p['break_even']),
            self::n($p['target_sell']),
            self::n($p['floor']),
            self::n($p['recent']),
            self::n($p['typical']),
            self::n($p['unrealized']),
            self::STATUS[$p['status'] ?? ''] ?? '',
            self::MARKET[$p['market'] ?? ''] ?? '',
            $p['stats_ready'] ? 1 : 0,
        ]), $feed['positions']);

        $body = implode(':', [
            self::PREFIX,
            $feed['game'],
            $feed['generated_at'],
            self::n($feed['through']),
            self::n($feed['prices_at']),
            $feed['prices_stale'] ? 1 : 0,
            // A margin is a percentage with at most two decimals; no trailing zeros.
            rtrim(rtrim(number_format($feed['margin'], 2, '.', ''), '0'), '.'),
            self::n($feed['summary']['realized']),
            self::n($feed['summary']['unrealized']),
            self::n($feed['summary']['stock_at_floor']),
            $feed['truncated'] ? 1 : 0,
            implode(';', $positions),
        ]);

        return $body.':'.hash('adler32', $body);
    }

    private static function n(int|float|null $v): string
    {
        return $v === null ? '' : (string) (int) $v;
    }
}
