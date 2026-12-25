<?php

use App\Http\Controllers\AddonImportController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AlertUnsubscribeController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DataExportController;
use App\Http\Controllers\DemoController;
use App\Http\Controllers\DeviceController;
use App\Http\Controllers\GameController;
use App\Http\Controllers\ImpersonationController;
use App\Http\Controllers\ItemController;
use App\Http\Controllers\PositionsController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ScoreboardController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SetupController;
use App\Http\Controllers\StatsController;
use App\Http\Controllers\TradesController;
use App\Http\Controllers\TradesImportController;
use App\Http\Controllers\UploadController;
use App\Http\Controllers\WelcomeController;
use App\Support\TipJar;
use App\View\Components\AppLayout;
use Illuminate\Support\Facades\Route;

Route::get('/', WelcomeController::class);
Route::view('/about', 'pages.about')->name('about');
Route::view('/privacy', 'pages.privacy')->name('privacy');
Route::view('/terms', 'pages.terms')->name('terms');
Route::get('/donate', fn () => TipJar::enabled() ? view('pages.donate') : abort(404))->name('donate');
Route::get('/stats', StatsController::class)->name('stats');
Route::get('/scoreboard', ScoreboardController::class)->name('scoreboard');
Route::get('/alerts/unsubscribe/{user}', [AlertUnsubscribeController::class, 'show'])->middleware('signed')->name('alerts.unsubscribe');
Route::post('/alerts/unsubscribe/{user}', [AlertUnsubscribeController::class, 'store'])->middleware(['signed', 'throttle:20,60'])->name('alerts.unsubscribe.store');
Route::post('/demo', DemoController::class)->middleware(['guest', 'throttle:20,60'])->name('demo');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::post('/game', [GameController::class, 'switch'])->name('game.switch');
    Route::get('/dashboard', DashboardController::class)->name('dashboard');
    Route::get('/positions', [PositionsController::class, 'index'])->name('positions.index');

    foreach (['trades' => ['Trades', AppLayout::GAMES_ONE], 'reconcile' => ['Reconcile', AppLayout::GAMES_ONE], 'recipes' => ['Recipes', AppLayout::GAMES_ONE], 'market' => ['Market', AppLayout::GAMES_MARKET], 'scan' => ['Scan', AppLayout::GAMES_ONE], 'calculator' => ['Calculator', AppLayout::GAMES_MARKET]] as $page => [$title, $games]) {
        Route::view("/{$page}", 'livewire-page', ['title' => $title, 'livewire' => $page, 'games' => $games])->name("{$page}.index");
    }

    Route::get('/setup', [SetupController::class, 'show'])->name('setup.show');
    Route::get('/addon/import', [AddonImportController::class, 'show'])->name('addon.import');
    Route::get('/items/{item}', [ItemController::class, 'show'])->whereNumber('item')->name('items.show');
    Route::get('/trades/export', [TradesController::class, 'export'])->middleware('not.impersonating')->name('trades.export');
    Route::get('/trades/import', [TradesImportController::class, 'create'])->name('trades.import.create');
    Route::get('/trades/import/template', [TradesImportController::class, 'template'])->name('trades.import.template');
    Route::post('/trades/import', [TradesImportController::class, 'store'])->middleware('throttle:trades-import')->name('trades.import.store');

    Route::get('/uploads', [UploadController::class, 'index'])->name('uploads.index');
    Route::post('/uploads', [UploadController::class, 'store'])->middleware('throttle:manual-upload')->name('uploads.store');
    Route::delete('/uploads/{upload}', [UploadController::class, 'destroy'])->whereNumber('upload')->name('uploads.destroy');

    Route::patch('/profile/scoreboard', [ProfileController::class, 'updateScoreboard'])->middleware('throttle:10,60')->name('profile.scoreboard');

    Route::get('/settings', [SettingsController::class, 'edit'])->name('settings.edit');
    Route::patch('/settings', [SettingsController::class, 'update'])->name('settings.update');
    Route::get('/settings/export', DataExportController::class)->middleware(['not.impersonating', 'throttle:5,60'])->name('settings.export');

    // Works while the desktop app is switched off too.
    Route::delete('/settings/pcs/{device}', [DeviceController::class, 'destroy'])->whereNumber('device')->name('devices.destroy');

    // Connecting a PC: the desktop app opens this page (DeviceLinkService).
    Route::middleware(['desktop', 'throttle:link'])->group(function () {
        Route::get('/link/{code}', [DeviceController::class, 'show'])->name('link.show');
        Route::post('/link/{code}', [DeviceController::class, 'approve'])->name('link.approve');
        Route::delete('/link/{code}', [DeviceController::class, 'cancel'])->name('link.cancel');
    });
});

// Admin: 404 for everyone else (see EnsureAdmin). Read-only pages plus impersonation.
Route::middleware(['auth', 'verified', 'admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', [AdminController::class, 'overview'])->name('overview');
    Route::get('/users', [AdminController::class, 'users'])->name('users');
    Route::get('/uploads', [AdminController::class, 'uploads'])->name('uploads');
    Route::get('/fetch', [AdminController::class, 'fetchRuns'])->name('fetch');
    Route::post('/fetch', [AdminController::class, 'fetchNow'])->middleware('throttle:6,60')->name('fetch.now');
    Route::post('/users/{user}/impersonate', [ImpersonationController::class, 'start'])->name('impersonate');
});

Route::middleware('auth')->group(function () {
    // Reachable while viewing as another account, who is not an admin.
    Route::post('/impersonate/stop', [ImpersonationController::class, 'stop'])->name('impersonate.stop');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';
