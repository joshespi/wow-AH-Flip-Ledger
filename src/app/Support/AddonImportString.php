<?php

namespace App\Support;

/**
 * The addon feed as one line the player pastes into `/wfl import` (addons cannot fetch anything).
 *
 *   WFL1:game:generated_at:through:prices_at:stale:margin:realized:unrealized:stock_at_floor:truncated:positions:adler32
 *
 * Positions are `;`-separated, each `id,held,avg,break_even,target_sell,floor,recent,typical,unrealized,status,market,ready`
 * (status p/u, market b/a, ready 1/0). Empty means null. No names: the addon asks the client, so
 * nothing here can carry a chat escape. More entries follow in the same field, all 12 fields wide
 * (the 1.2.0 parser needs exactly 12 per entry and reads each as a held-0 position it never shows;
 * 1.3.0+ ignores fields past the 12th, so none may be added):
 *   meta     `0,,saved_at,tsm_from,tsm_to,,,,,,,` (newest addon upload's file time and the TSM span,
 *            epochs, empty when unknown; the addon's merge cutoff, see ns.merge)
 *   per item `-id,,since,total,ago,sold,cost,tracked,,,,`: expiry counts up to through (ago = through
 *            minus the newest expiry, sold 1 or empty), the exact cost basis of held stock (copper)
 *            and tracked 1 when the ledger tracks the item (a buy or craft), so the addon books a
 *            lost deposit only where the site would. A tracked item without expiries is sent with
 *            since, total and ago 0 (1.3.0 needs numbers there) and the site's sold flag; the
 *            current addon reads total 0 as "no expiry counts". Only sent with a through.
 * The checksum (hex Adler-32 of everything before it) refuses a cut-off paste. The addon's parser
 * (Core.lua `ns.parseImport`) must stay in step.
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

        $savedAt = $feed['saved_at'] ?? null;
        $span = $feed['tsm_span'] ?? null;
        if ($savedAt !== null || $span !== null) {
            $positions[] = implode(',', [0, '', self::n($savedAt), self::n($span[0] ?? null), self::n($span[1] ?? null), '', '', '', '', '', '', '']);
        }

        // Per item: expiry counts, cost basis and tracked flag; 1.3.0 needs a through to read any.
        $items = [];
        if ($feed['through'] !== null) {
            foreach ($feed['expiries'] ?? [] as $e) {
                $items[$e['item_id']] = [$e['since'], $e['total'], $feed['through'] - $e['last_expired_at'], $e['sold'], null, false];
            }
            foreach ($feed['tracked'] ?? [] as $t) {
                $items[$t['item_id']] ??= [0, 0, 0, $t['sold'], null, false];
                $items[$t['item_id']][4] = $t['cost'];
                $items[$t['item_id']][5] = true;
            }
        }
        foreach ($items as $id => [$since, $total, $ago, $sold, $cost, $tracked]) {
            $positions[] = implode(',', [-$id, '', $since, $total, $ago, $sold ? 1 : '', self::n($cost), $tracked ? 1 : '', '', '', '', '']);
        }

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
