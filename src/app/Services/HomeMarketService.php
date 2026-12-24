<?php

namespace App\Services;

use App\Models\User;
use App\Support\AuctionMarket;
use App\Support\Game;
use App\Support\MarketHome;
use Illuminate\Support\Facades\DB;

/** Saves the home market MarketHome reads (`users.home_markets`, game => "realm|house"). */
class HomeMarketService
{
    /**
     * @param  string|null  $market  an AuctionMarket::key() among MarketHome::options(); null goes back to the newest scan
     *
     * @throws \InvalidArgumentException
     */
    public function set(User $user, string $game, ?string $market): void
    {
        $user->assertWritable();

        if (! Game::valid($game) || ! Game::market($game)->hasHouses()) {
            throw new \InvalidArgumentException('This game has no separate auction houses.');
        }

        if ($market !== null) {
            $chosen = AuctionMarket::parse($market);

            if ($chosen === null || ! $chosen->in(MarketHome::options($user, $game))) {
                throw new \InvalidArgumentException('Pick one of the auction houses you have scanned.');
            }
        }

        DB::transaction(function () use ($user, $game, $market) {
            // Read again under the lock: another tab may have saved another game's.
            $stored = User::whereKey($user->id)->lockForUpdate()->first(['id', 'home_markets'])?->home_markets;
            $homes = is_array($stored) ? $stored : [];

            if ($market === null) {
                unset($homes[$game]);
            } else {
                $homes[$game] = $market;
            }

            $user->forceFill(['home_markets' => $homes === [] ? null : $homes])->save();
        });
    }
}
