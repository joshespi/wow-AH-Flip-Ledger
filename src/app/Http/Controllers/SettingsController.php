<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\HomeMarketService;
use App\Support\Game;
use App\Support\MarketHome;
use DateTimeZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;

class SettingsController extends Controller
{
    /** field => [rule, min, max, step]: validated here, and the form's inputs carry the same limits. */
    private const NUMBERS = [
        'target_margin_pct' => ['numeric', 0, 500, 0.01],
        'market_share_pct' => ['numeric', 0.1, 100, 0.1],
        'stale_minutes' => ['integer', 5, 1440, 1],
    ];

    public function __construct(private HomeMarketService $homes) {}

    public function edit(Request $request): View
    {
        return view('settings.edit', [
            'user' => $request->user(),
            'timezones' => DateTimeZone::listIdentifiers(),
            'regions' => config('ledger.regions'),
            'limits' => self::NUMBERS,
            'pcs' => $request->user()->tokens()->latest('id')->get(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'timezone' => ['required', 'string', 'timezone:all'],
            'region' => ['required', 'string', Rule::in(array_keys(config('ledger.regions')))],
            'home_markets' => ['sometimes', 'array'],
            'home_markets.*' => ['nullable', 'string'],
            // Checkboxes post 0/1 (a hidden 0 comes first); a partial post leaves them alone.
            'alerts_enabled' => ['sometimes', 'boolean'],
            'alert_buy_target' => ['sometimes', 'boolean'],
            'alert_sell_target' => ['sometimes', 'boolean'],
            'alert_profit' => ['sometimes', 'boolean'],
        ] + array_map(
            // `sometimes`: the form always sends them, but a partial post shouldn't reset them.
            fn (array $n): array => ['sometimes', $n[0], "between:{$n[1]},{$n[2]}"],
            self::NUMBERS,
        ));

        // In one transaction: a part that is refused leaves the parts before it unsaved too.
        DB::transaction(function () use ($request, &$data): void {
            $user = $request->user();

            // The game checkboxes only count when their form marker came along (a partial post leaves them alone).
            if ($request->has('games_form')) {
                $games = $request->validate(['games' => ['required', 'array', 'min:1'], 'games.*' => [Rule::in(Game::GAMES)]], [
                    'games.required' => __('Keep at least one game on.'),
                ])['games'];
                $user->setEnabledGames($games);
            }

            // Empty = remember the last choice.
            if ($request->has('default_game_form')) {
                $data['default_game'] = $request->validate([
                    'default_game' => ['nullable', Rule::in($user->gameViews())],
                ])['default_game'] ?? null;
            }

            // Before the region is saved: the form offered the markets of the old one.
            $this->saveHomes($user, $data['home_markets'] ?? []);
            $user->update(Arr::except($data, 'home_markets'));
        });

        // A changed default also takes effect now.
        if (($data['default_game'] ?? null) !== null) {
            session()->forget('game_view');
        }

        return back()->with('status', 'settings-updated');
    }

    /**
     * @param  array<string, ?string>  $homes  game => AuctionMarket::key(), null for automatic
     *
     * @throws ValidationException
     */
    private function saveHomes(User $user, array $homes): void
    {
        foreach ($homes as $game => $market) {
            if ($market === (Game::valid($game) ? MarketHome::stored($user, $game)?->key() : null)) {
                continue;
            }

            try {
                $this->homes->set($user, (string) $game, $market);
            } catch (InvalidArgumentException $e) {
                throw ValidationException::withMessages(["home_markets.{$game}" => $e->getMessage()]);
            }
        }
    }
}
