<?php

use App\Http\Controllers\Api\AddonFeedController;
use App\Http\Controllers\Api\DeviceLinkController;
use App\Http\Controllers\Api\IngestController;
use App\Http\Controllers\Api\PingController;
use App\Http\Middleware\FlushLedgerCache;
use Illuminate\Support\Facades\Route;

// The desktop app's API. DesktopApi (global middleware) answers 404 while ledger.desktop.enabled is
// off and limits each IP before auth; the named `ingest` limiter runs after auth, per token. The
// version gate (426) goes last, so a bad token is still a 401.
Route::prefix('v1')->name('api.')->group(function () {
    Route::post('/link', [DeviceLinkController::class, 'start'])->middleware(['throttle:link-start', 'client.version'])->name('link');
    Route::post('/link/token', [DeviceLinkController::class, 'token'])->name('link.token');

    Route::middleware(['auth:sanctum', 'abilities:ingest', 'verified'])->group(function () {
        // No version gate: an outdated app can still disconnect.
        Route::delete('/link', [DeviceLinkController::class, 'destroy'])->middleware('throttle:ping')->name('link.destroy');
        Route::get('/ping', PingController::class)->middleware(['throttle:ping', 'client.version'])->name('ping');
        Route::post('/ingest', IngestController::class)->middleware(['throttle:ingest', 'client.version', FlushLedgerCache::class])->name('ingest');
    });

    Route::get('/addon-feed', AddonFeedController::class)
        ->middleware(['auth:sanctum', 'abilities:feed', 'verified', 'throttle:addon-feed', 'client.version'])->name('addon-feed');
});
