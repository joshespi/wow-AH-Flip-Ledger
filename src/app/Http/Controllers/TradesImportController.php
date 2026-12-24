<?php

namespace App\Http\Controllers;

use App\Services\TradesImportService;
use App\Support\Csv;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TradesImportController extends Controller
{
    /** Pasted text is flashed back on an error so it can be fixed, but not a whole 1 MB paste. */
    private const MAX_FLASH_BYTES = 64 * 1024;

    public function create(Request $request): View
    {
        return view('trades.import', ['game' => $request->user()->activeGame()]);
    }

    public function template(Request $request): StreamedResponse
    {
        $template = TradesImportService::template($request->user()->activeGame());

        return response()->streamDownload(
            fn () => print ($template."\n"),
            'trades-template.csv',
            Csv::HEADERS,
        );
    }

    public function store(Request $request, TradesImportService $import): RedirectResponse
    {
        $user = $request->user();
        $request->validate([
            'game' => ['required', 'string', Rule::in($user->enabledGames())],
            'csv' => ['nullable', 'file', 'max:'.intdiv(TradesImportService::MAX_BYTES, 1024)],
            'csv_text' => ['nullable', 'string', 'max:'.TradesImportService::MAX_BYTES],
        ]);

        // The game the form was drawn for; a switch in another tab must not send the buys elsewhere (LocksGame::writeGame()).
        $game = (string) $request->input('game');
        if ($game !== $user->activeGame()) {
            return back()->withInput($this->keepText($request))->withErrors(['game' => __('The game changed in another tab. Reload this page.')]);
        }

        $file = $request->file('csv');
        $content = $file ? (string) file_get_contents($file->getRealPath()) : (string) $request->input('csv_text');

        if (trim($content) === '') {
            return back()->withErrors(['csv' => __('Choose a CSV file or paste its contents.')]);
        }

        try {
            $result = $import->import($user, $content, $game);
        } catch (InvalidArgumentException $e) {
            return back()->withInput($this->keepText($request))->withErrors(['csv' => $e->getMessage()]);
        }

        return redirect()->route('trades.import.create')->with('imported', $result);
    }

    /** @return array<string, mixed> */
    private function keepText(Request $request): array
    {
        return strlen((string) $request->input('csv_text')) <= self::MAX_FLASH_BYTES ? $request->only('csv_text') : [];
    }
}
