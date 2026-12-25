<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\DeviceLinkService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The desktop app's half of connecting a PC (DeviceLinkService); start and token have no auth, there is no token yet. */
class DeviceLinkController extends Controller
{
    /** POST /api/v1/link {name}: the app opens `url` in the browser, then polls with `device_code`. */
    public function start(Request $request, DeviceLinkService $links): JsonResponse
    {
        $name = $request->input('name');
        $link = $links->start(is_string($name) ? $name : '');

        return response()->json($link + [
            'url' => route('link.show', $link['user_code']),
            'expires_in' => DeviceLinkService::TTL,
            'interval' => DeviceLinkService::INTERVAL,
        ]);
    }

    /** POST /api/v1/link/token {device_code}: 202 while the user decides, 200 with the token once, 403 cancelled, 410 expired. */
    public function token(Request $request, DeviceLinkService $links): JsonResponse
    {
        $device = $request->input('device_code');
        $result = $links->claim(is_string($device) ? $device : '');

        return response()->json($result, match ($result['status']) {
            DeviceLinkService::APPROVED => 200,
            DeviceLinkService::PENDING => 202,
            DeviceLinkService::CANCELLED => 403,
            default => 410,
        })->header('Cache-Control', 'no-store');
    }

    /** DELETE /api/v1/link: the app's Disconnect button; the token it came with stops working. */
    public function destroy(Request $request, DeviceLinkService $links): JsonResponse
    {
        $links->disconnect($request->user(), (int) $request->user()->currentAccessToken()->getKey());

        return response()->json(['status' => 'disconnected']);
    }
}
