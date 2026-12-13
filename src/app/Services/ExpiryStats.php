<?php

namespace App\Services;

use App\Models\User;
use App\Support\Utc;
use Illuminate\Support\Facades\DB;

final class ExpiryStats
{
    /**
     * Expired auction rows per item, newest expiry first. Items with no expiries are omitted.
     *
     * @param  ?list<int>  $ids
     * @return list<array{item_id: int, since: int, total: int, last_expired_at: int, sold: bool}>
     */
    public static function forItems(User $user, string $game, ?array $ids, int $cap): array
    {
        $expiries = DB::table('tsm_expired')->ownedBy($user)->inGame($game);
        $items = (clone $expiries)
            ->when($ids !== null, fn ($query) => $query->whereIntegerInRaw('item_id', $ids))
            ->groupBy('item_id')->selectRaw('item_id, count(*) as total, max(at) as last_at')
            ->orderByDesc('last_at')->orderBy('item_id')->limit($cap);

        $lastSale = DB::table('tsm_sales')->ownedBy($user)->inGame($game)
            ->where('source', TsmData::SOURCE_AUCTION)->whereColumn('item_id', 'expiry_items.item_id')
            ->selectRaw('max(sold_at)');
        $itemsWithSales = DB::query()->fromSub($items, 'expiry_items')->select('expiry_items.*')->selectSub($lastSale, 'sold_at');

        $afterSale = $expiries->whereColumn('item_id', 'history.item_id')->whereColumn('at', '>', 'history.sold_at')
            ->selectRaw('count(*)');

        return DB::query()->fromSub($itemsWithSales, 'history')->select('history.*')->selectSub($afterSale, 'since')
            ->orderByDesc('last_at')->orderBy('item_id')
            ->get()
            ->map(fn (object $row): array => [
                'item_id' => (int) $row->item_id,
                'since' => (int) ($row->sold_at === null ? $row->total : $row->since),
                'total' => (int) $row->total,
                'last_expired_at' => Utc::ts($row->last_at),
                'sold' => $row->sold_at !== null,
            ])
            ->all();
    }
}
