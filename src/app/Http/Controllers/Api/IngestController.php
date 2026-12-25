<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RecordActivity;
use App\Models\Upload;
use App\Services\IngestService;
use App\Support\Bounds;
use App\Support\Game;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /api/v1/ingest, called by the desktop app. The body is the raw WowFlipLedger.lua or
 * TradeSkillMaster.lua, gzipped or not. Headers: X-Wow-Game (retail|forever|classic, required),
 * X-File-Mtime (epoch seconds), X-Client-Version. The realms are not checked against the user's
 * games: the folder the app read the file from says which game it is.
 */
class IngestController extends Controller
{
    public function __invoke(Request $request, IngestService $ingest): JsonResponse
    {
        if ((int) $request->header('Content-Length') > config('ledger.ingest.max_request_bytes')) {
            return $this->refuse('Upload is too large.', 413);
        }

        $payload = $request->getContent();

        if ($payload === '') {
            return $this->refuse('The upload was empty.', 422);
        }

        // Never filed as retail by default.
        $game = $request->header('X-Wow-Game');

        if (! is_string($game) || ! Game::valid($game)) {
            return $this->refuse('Unknown game. Update the app.', 422);
        }

        $upload = $ingest->ingest(
            $request->user(),
            $payload,
            Bounds::count($request->header('X-File-Mtime')),
            $game,
            source: Upload::SOURCE_APP,
            clientVersion: $request->header('X-Client-Version'),
        );

        if (! $upload->failed()) {
            RecordActivity::note($request->user());
        }

        return response()->json([
            'status' => $upload->status,
            'upload_id' => $upload->id,
            'message' => $upload->failed() ? $upload->error : 'Data received.',
            'counts' => $upload->counts,
        ], ...match (true) {
            // The app retries a 503 but drops a 422 until the file changes.
            $upload->retryable => [503, ['Retry-After' => 60]],
            $upload->failed() => [422],
            default => [200],
        });
    }

    private function refuse(string $message, int $status): JsonResponse
    {
        return response()->json(['status' => Upload::STATUS_FAILED, 'message' => $message], $status);
    }
}
