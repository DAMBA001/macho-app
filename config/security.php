<?php

return [

    'registration' => [
        'per_minute' => (int) env('REGISTRATION_PER_MINUTE', 5),
        'per_hour' => (int) env('REGISTRATION_PER_HOUR', 20),
    ],

    'two_factor' => [
        'issuer' => env('TWO_FACTOR_ISSUER', env('APP_NAME', 'Laravel')),
        'recovery_codes' => 8,
        'max_attempts' => 5,
        'lockout_seconds' => 900,
        'challenge_seconds' => 600,
    ],

    /* Wrong passwords allowed when a user deletes their own account. */
    'account_deletion' => [
        'max_attempts' => 5,
        'lockout_seconds' => 900,
    ],

    /*
     * Headers added to web responses that do not set their own.
     * SAMEORIGIN keeps the captive portal preview frame working.
     */
    'headers' => [
        'X-Frame-Options' => 'SAMEORIGIN',
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'same-origin',
    ],

    /*
     * Sensitive actions that need a recent password confirmation.
     * Route names may use * wildcards. Other modules can add names here
     * or apply the "reconfirm" middleware to their own routes.
     */
    'reconfirm' => [
        'timeout' => (int) env('RECONFIRM_TIMEOUT', 900),
        'routes' => [
            'team.store',
            'team.update',
            'team.destroy',
            'mikrotik-devices.store',
            'mikrotik-devices.update',
            'mikrotik-devices.destroy',
            'mikrotik-devices.push-monitoring.update',
            'sites.destroy',
        ],
    ],

];
