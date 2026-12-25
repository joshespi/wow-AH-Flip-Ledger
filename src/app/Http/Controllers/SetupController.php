<?php

namespace App\Http\Controllers;

use Illuminate\View\View;

class SetupController extends Controller
{
    public function show(): View
    {
        $desktop = config('ledger.desktop');

        return view('setup.show', [
            'addonUrl' => config('ledger.addon.url'),
            'appUrl' => match (true) {
                ! $desktop['enabled'] => null,
                (bool) $desktop['latest_version'] => $desktop['releases_url'].'/tag/desktop-v'.$desktop['latest_version'],
                default => $desktop['releases_url'],
            },
        ]);
    }
}
