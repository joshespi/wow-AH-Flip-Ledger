<?php

namespace App\Http\Controllers;

use App\Services\AddonFeedService;
use App\Support\AddonImportString;
use App\Support\Game;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The paste-in string for `/wfl import`: the active game's positions, prices and P/L. */
class AddonImportController extends Controller
{
    public function show(Request $request, AddonFeedService $feeds): View
    {
        $game = $request->user()->activeGame();
        $feed = $feeds->forUser($request->user(), $game);

        return view('addon.import', [
            'game' => $game,
            'feed' => $feed,
            'string' => AddonImportString::encode($feed),
            'scanned' => ! Game::market($game)->sharedCatalog(),
        ]);
    }
}
