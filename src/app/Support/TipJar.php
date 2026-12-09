<?php

namespace App\Support;

/** The tip jar (footer link and /donate) is on when any payment option is configured. */
final class TipJar
{
    public static function enabled(): bool
    {
        return (bool) (config('ledger.venmo') || config('ledger.github_sponsors') || config('ledger.bitcoin_address'));
    }
}
