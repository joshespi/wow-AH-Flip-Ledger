<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Upload;
use App\Services\AddonFeedService;
use App\Support\AddonImportString;
use App\Support\Game;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /api/v1/addon-feed?game=: the `/wfl import` text, which the desktop app puts into the game. */
class AddonFeedController extends Controller
{
    public function __invoke(Request $request, AddonFeedService $feeds): JsonResponse
    {
        $game = $request->query('game');

        if (! Game::valid($game)) {
            return response()->json(['status' => Upload::STATUS_FAILED, 'message' => 'Unknown game. Update the app.'], 422);
        }

        return response()->json([
            'status' => Upload::STATUS_OK,
            'game' => $game,
            'feed' => AddonImportString::encode($feeds->forUser($request->user(), $game)),
        ])->header('Cache-Control', 'no-store');
    }
}
