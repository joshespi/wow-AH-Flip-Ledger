<?php

namespace App\Services;

use App\Mail\PriceAlertsMail;
use App\Models\User;
use App\Support\Bulk;
use App\Support\ItemName;
use App\Support\MarketStats;
use App\Support\Utc;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Price alerts for one user, from the latest prices of each game (the home market's, in a game with houses). Three opt-in rules:
 *  - buy_target:  a watchlisted item's floor is at or under its buy target;
 *  - sell_target: a watchlisted item's floor is at or over its sell target;
 *  - profit:      a held position's floor now clears its break-even after the AH cut.
 *
 * Each (game, item, rule) has a stored on/off state. An email goes out on the change to "on", never
 * while it stays on, and not again within the cooldown of the last email for that pair even if
 * it flaps. A user gets at most one email per run listing everything that fired. States are
 * saved only after the email was handed to the mailer, so a failure retries on the next run.
 * Items whose own price is too old to alert on keep their state and wait for a newer one.
 * Floors are exact, so the rules need no price history.
 */
class AlertService
{
    public function __construct(private WatchlistService $watchlist, private PositionsService $positions) {}

    /**
     * Evaluates, mails and records. Returns the number of alerts sent. Games not named are left as they are.
     *
     * @param  array<string, ?int>  $games  game => oldest price time that may alert (null: any age)
     */
    public function run(User $user, array $games, ?int $now = null): int
    {
        $now ??= time();
        $current = $old = [];

        foreach ($games as $game => $since) {
            $found = $this->current($user, $game);
            $current += $found;
            $old += $since === null ? [] : $this->olderThan($user, $game, $since, $found);
        }

        $states = DB::table('alert_states')->ownedBy($user)->inGame(array_keys($games))->get()
            ->keyBy(fn ($s) => self::key($s->game, $s->kind, (int) $s->item_id));

        $cooldown = (int) config('ledger.alerts.cooldown_hours') * Utc::HOUR;
        $cap = (int) config('ledger.alerts.max_items_per_email');
        $send = [];
        $rows = [];

        foreach (array_diff_key($current, $old) as $key => $c) {
            $prev = $states[$key] ?? null;
            $lastSent = $prev?->last_sent_at;
            $becameOn = $c['on'] && ($prev === null || ! $prev->is_on);
            $cooling = $lastSent !== null && $now - Utc::ts($lastSent) < $cooldown;

            if ($becameOn && ! $cooling) {
                if (count($send) >= $cap) {
                    continue; // left as it was, so the next run picks it up
                }

                $send[$key] = $c;
                $lastSent = Utc::sql($now);
            }

            // Most pairs don't change between runs; only write the ones that did.
            if ($prev === null || (bool) $prev->is_on !== $c['on'] || $prev->last_sent_at !== $lastSent) {
                $rows[] = ['user_id' => $user->id, 'game' => $c['game'], 'item_id' => $c['item_id'], 'kind' => $c['kind'], 'is_on' => $c['on'],
                    'last_sent_at' => $lastSent, 'updated_at' => Utc::sql($now)];
            }
        }

        if ($send !== []) {
            Mail::to($user->email)->send(new PriceAlertsMail($user, array_values($send)));
        }

        DB::transaction(function () use ($user, $rows, $current, $states) {
            // Pairs that no longer exist (item unwatched, target cleared, rule switched off) start fresh if they return.
            $gone = [];

            foreach ($states->keys()->diff(array_keys($current)) as $key) {
                [$game, $kind, $item] = explode(':', $key, 3);
                $gone[$game][$kind][] = (int) $item;
            }

            foreach ($gone as $game => $kinds) {
                foreach ($kinds as $kind => $items) {
                    DB::table('alert_states')->ownedBy($user)->inGame($game)->where('kind', $kind)->whereIn('item_id', $items)->delete();
                }
            }

            Bulk::upsert('alert_states', $rows, ['user_id', 'game', 'item_id', 'kind'], ['is_on', 'last_sent_at', 'updated_at']);
        });

        return count($send);
    }

    /**
     * The current on/off state of every (item, rule) this user has switched on, in one game. One
     * without a price is off but listed, so its stored state, and with it the cooldown, is kept.
     *
     * @return array<string, array{game: string, kind: string, item_id: int, name: string, on: bool, floor: ?int, target: ?int}>
     */
    public function current(User $user, string $game): array
    {
        $out = [];

        if ($user->alert_buy_target || $user->alert_sell_target) {
            foreach ($this->watchlist->rows($user, $game) as $r) {
                if ($user->alert_buy_target && $r['buy'] !== null) {
                    $out[self::key($game, 'buy_target', $r['item_id'])] = ['game' => $game, 'kind' => 'buy_target', 'item_id' => $r['item_id'], 'name' => $r['name'], 'on' => $r['at_buy'], 'floor' => $r['floor'], 'target' => $r['buy']];
                }

                if ($user->alert_sell_target && $r['sell'] !== null) {
                    $out[self::key($game, 'sell_target', $r['item_id'])] = ['game' => $game, 'kind' => 'sell_target', 'item_id' => $r['item_id'], 'name' => $r['name'], 'on' => $r['at_sell'], 'floor' => $r['floor'], 'target' => $r['sell']];
                }
            }
        }

        if ($user->alert_profit) {
            $open = $this->positions->forUser($user, $game, events: false)->open();
            $ids = array_map(fn ($p) => $p->itemId, $open);
            $namer = ItemName::watchlistNamer($user, $game);
            $names = $namer === null ? ItemName::catalogNames($ids) : ItemName::forUser($namer, $game, $ids);

            foreach ($open as $p) {
                $out[self::key($game, 'profit', $p->itemId)] = ['game' => $game, 'kind' => 'profit', 'item_id' => $p->itemId, 'name' => ItemName::display($names[$p->itemId] ?? null, $p->itemId), 'on' => $p->status === 'profit', 'floor' => $p->floor, 'target' => (int) ceil($p->breakEven ?? 0)];
            }
        }

        return $out;
    }

    /**
     * The entries of $current whose item was last priced before $since, or never. A scan covers only what was
     * browsed, so a fresh market can hold items with old floors.
     *
     * @param  array<string, array<string, mixed>>  $current
     * @return array<string, array<string, mixed>>
     */
    private function olderThan(User $user, string $game, int $since, array $current): array
    {
        $stats = MarketStats::forItems($user, $game, array_values(array_unique(array_column($current, 'item_id'))));
        // taken_at is the start of the scan's hour.
        $hour = intdiv($since, Utc::HOUR) * Utc::HOUR;

        return array_filter($current, fn (array $c) => ! isset($stats[$c['item_id']]) || Utc::ts((string) $stats[$c['item_id']]->taken_at) < $hour);
    }

    private static function key(string $game, string $kind, int $itemId): string
    {
        return "{$game}:{$kind}:{$itemId}";
    }
}
