<?php

namespace App\Http\Controllers;

use App\Services\ItemDetailService;
use App\Support\Game;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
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

        // A line per other market, medians only; the home market's label says which it is when there are several.
        $home = Arr::first($data['markets'], fn (array $m) => $m['home']);
        $others = array_values(array_filter($data['markets'], fn (array $m) => ! $m['home']));
        $lines = array_map(fn (array $m, int $n) => ['label' => $m['market']->label(), ...Game::marketLine($n),
            'points' => array_map(fn (array $d) => [$d['ts'], $d['median']], $m['daily'])], $others, array_keys($others));
        $median = __('Daily median floor');

        // Everything the chart needs, in copper and epoch seconds; the script converts.
        $chart = [
            'daily' => $data['daily'],
            'markets' => $lines,
            'steps' => $data['steps'],
            'buys' => $data['buys'],
            'sales' => $data['sales'],
            'typical' => $market['typical'] ?? null,
            'hist60' => $market['hist60'] ?? null,
            'labels' => [
                'median' => $home !== null && $others !== [] ? $median.' ('.$home['market']->label().')' : $median,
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
