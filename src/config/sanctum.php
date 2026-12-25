<?php

// Bearer tokens for the desktop app only (routes/api.php).
return [
    // No session guard: a signed-in browser must never authenticate an API call (no CSRF check there).
    'guard' => [],

    'stateful' => [],

    // No SPA, so no /sanctum/csrf-cookie.
    'routes' => false,

    // Until the PC is disconnected or the password changes.
    'expiration' => null,

    // Recognizable, so secret scanners can spot a leaked token.
    'token_prefix' => 'wfl_',
];
