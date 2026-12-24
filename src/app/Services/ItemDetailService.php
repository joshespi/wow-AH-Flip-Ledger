<?php

namespace App\Services;

use App\Models\User;
use App\Support\AuctionMarket;
use App\Support\Game;
use App\Support\ItemName;
use App\Support\LedgerTimeline;
use App\Support\MarketStats;
use App\Support\Money;
use App\Support\Utc;
use Illuminate\Support\Arr;

/**
 * Everything the item page shows for one commodity: the user's own timeline (buys, sales,
 * expiries, cancellations, lost deposits), the running position after each buy and sale, the market numbers
 * and the daily price series. The timeline and position are LedgerService's own replay
 * (LedgerTimeline); every row is replayed, only the timeline shown is capped.
 */
class ItemDetailService
{
    public const TIMELINE_ROWS = 100;

    public const CHART_DAYS = 90;

    public function __construct(private LedgerService $ledger, private ItemMarketsService $markets) {}

    /**
     * Null when the user has no history with the item and no prices exist for it in any market.
     * `market` and `daily` are the home market's; `markets` compares all of them (ItemMarketsService),
     * empty for a game without houses.
     *
     * @return ?array{
     *     id: int, name: string,
     *     timeline: list<array<string, mixed>>, timeline_total: int,
     *     position: array{held: int, avg: ?float, realized: int, own_qty: int},
     *     steps: list<array{ts: int, held: int, avg: ?float}>,
     *     buys: list<array{ts: int, unit: int, qty: int}>, sales: list<array{ts: int, unit: int, qty: int}>,
     *     market: ?array<string, mixed>, daily: list<array{ts: int, median: int, min: int}>,
     *     markets: list<array{market: AuctionMarket, home: bool, stats: ?array<string, mixed>, daily: list<array{ts: int, median: int, min: int}>}>,
     *     sale_range: ?array{high: int, low: int, avg: int}, expired_after_sale: array{count: int, sold: bool}
     * }
     */
    public function forUser(User $user, int $itemId, string $game): ?array
    {
        $tl = new LedgerTimeline($itemId, self::TIMELINE_ROWS);
        $this->ledger->run(LedgerEvents::forUser($user, $game, $itemId, $tl));

        $markets = array_map(fn (array $m): array => [
            'market' => $m['market'], 'home' => $m['home'], 'stats' => $this->stats($m['stat']), 'daily' => $this->live($m['daily'], $m['stat']),
        ], $this->markets->forItem($user, $game, $itemId, self::CHART_DAYS));

        if (Game::market($game)->hasHouses()) {
            $home = Arr::first($markets, fn (array $m): bool => $m['home']) ?? ['stats' => null, 'daily' => []];
        } else {
            $stat = MarketStats::forItems($user, $game, [$itemId])[$itemId] ?? null;
            $home = ['stats' => $this->stats($stat), 'daily' => $this->live(Game::market($game)->itemDaily($user, $itemId, self::CHART_DAYS, AuctionMarket::unknown()), $stat)];
        }

        $name = ItemName::forUser($user, $game, [$itemId])[$itemId] ?? null;

        if ($tl->total === 0 && $home['stats'] === null && $home['daily'] === [] && $markets === [] && $name === null) {
            return null;
        }

        $expiry = ExpiryStats::forItems($user, $game, [$itemId], 1)[0] ?? null;

        return [
            'id' => $itemId,
            'name' => ItemName::display($name, $itemId),
            'timeline' => array_reverse($tl->rows),
            'timeline_total' => $tl->total,
            'position' => $tl->position,
            'steps' => $tl->steps,
            'buys' => $tl->buys,
            'sales' => $tl->sales,
            'market' => $home['stats'],
            'daily' => $home['daily'],
            'markets' => $markets,
            'sale_range' => $this->saleRange($tl->sales),
            'expired_after_sale' => ['count' => $expiry['since'] ?? 0, 'sold' => $expiry['sold'] ?? $tl->sales !== []],
        ];
    }

    /**
     * Highest, lowest and units-weighted average unit price, net of the AH cut.
     *
     * @param  list<array{ts: int, unit: int, qty: int}>  $sales
     * @return ?array{high: int, low: int, avg: int}
     */
    private function saleRange(array $sales): ?array
    {
        $units = array_column($sales, 'unit');
        $qty = array_sum(array_column($sales, 'qty'));

        if ($units === [] || $qty <= 0) {
            return null;
        }

        $total = array_sum(array_map(fn (array $s): int => $s['qty'] * $s['unit'], $sales));

        return ['high' => max($units), 'low' => min($units), 'avg' => Money::unit($total, $qty)];
    }

    /** Market numbers; derived ones are null until the item has enough history. */
    private function stats(?object $s): ?array
    {
        if ($s === null) {
            return null;
        }

        return [
            'floor' => (int) $s->floor,
            'quantity' => (int) $s->quantity,
            ...MarketStats::numbers($s),
            'days' => (int) $s->days_of_data,
            'ready' => MarketStats::ready($s),
            'taken_at' => Utc::ts($s->taken_at),
        ];
    }

    /**
     * Daily floors (anchored at the newest day we hold, not the clock), then the latest snapshot as
     * a final point.
     *
     * @param  list<array{ts: int, median: int, min: int}>  $daily
     * @return list<array{ts: int, median: int, min: int}>
     */
    private function live(array $daily, ?object $stat): array
    {
        if ($stat !== null) {
            $daily[] = ['ts' => Utc::ts($stat->taken_at), 'median' => (int) $stat->floor, 'min' => (int) $stat->floor, 'live' => true];
        }

        return $daily;
    }
}
