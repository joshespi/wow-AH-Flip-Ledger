<?php

namespace App\Http\Controllers;

use App\Services\ItemDetailService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ItemController extends Controller
{
    public function show(Request $request, ItemDetailService $details, int $item): View
    {
        // ?game= picks one of the user's enabled games and pins the page to it; anything else
        // follows the switch (the active game).
        $user = $request->user();
        $pinned = $user->enabledGame($request->query('game'));
        $game = $pinned ?? $user->activeGame();

        $data = $details->forUser($user, $item, $game) ?? abort(404);

        $market = $data['market'];

        // Everything the chart needs, in copper and epoch seconds; the script converts.
        $chart = [
            'daily' => $data['daily'],
            'steps' => $data['steps'],
            'buys' => $data['buys'],
            'sales' => $data['sales'],
            'typical' => $market['typical'] ?? null,
            'hist60' => $market['hist60'] ?? null,
            'labels' => [
                'median' => __('Daily median floor'),
                'ma' => __('7-day average'),
                'min' => __('Daily low'),
                'typical' => __('Typical (30d)'),
                'hist60' => __('60d average'),
                'avg' => __('My average cost'),
                'buys' => __('My buys'),
                'sales' => __('My sales (after cut)'),
            ],
        ];

        return view('items.show', ['d' => $data, 'chart' => $chart, 'game' => $game, 'pinned' => $pinned]);
    }
}
