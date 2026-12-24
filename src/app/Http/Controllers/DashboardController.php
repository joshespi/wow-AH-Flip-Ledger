<?php

namespace App\Http\Controllers;

use App\Services\CombinedService;
use App\Services\GoldService;
use App\Services\PositionsService;
use App\Services\RealizedHousesService;
use App\Services\RealizedRangesService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(Request $request, PositionsService $positions, RealizedRangesService $ranges, RealizedHousesService $houses, CombinedService $combined, GoldService $gold): View
    {
        $user = $request->user();

        if ($user->viewsAll()) {
            $data = $combined->forUser($user);

            return view('combined', [
                'data' => $data,
                'gold' => $gold->chart($user, $user->enabledGames(), $data['summary']['total']['net_worth_stock']),
                'user' => $user,
                'rows' => (int) config('ledger.positions.dashboard_rows'),
            ]);
        }

        $game = $user->activeGame();
        $portfolio = $positions->forUser($user, $game);

        return view('dashboard', [
            'portfolio' => $portfolio,
            'ranges' => $ranges->build($user, $portfolio->realizedEvents),
            'houses' => $houses->split($game, $portfolio->realizedEvents),
            'gold' => $gold->chart($user, [$game], $portfolio->summary['net_worth_stock']),
            'user' => $user,
            'game' => $game,
            'rows' => (int) config('ledger.positions.dashboard_rows'),
        ]);
    }
}
