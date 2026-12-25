<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Upload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /api/v1/ping: the desktop app checks its token and version. Not activity (RecordActivity). */
class PingController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $last = $request->user()->uploads()->newest()->first();

        return response()->json([
            'status' => Upload::STATUS_OK,
            'user' => $request->user()->name,
            'min_client_version' => config('ledger.desktop.min_client_version'),
            'latest_version' => config('ledger.desktop.latest_version') ?: null,
            'server_time' => time(),
            'last_upload' => $last === null ? null : [
                'status' => $last->status,
                'game' => $last->game,
                'received_at' => $last->received_at->toIso8601String(),
            ],
        ]);
    }
}
