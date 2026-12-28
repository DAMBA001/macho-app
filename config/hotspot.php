<?php

return [

    /* Public address of the captive portal. Falls back to APP_URL. */
    'portal_url' => env('HOTSPOT_PORTAL_URL'),

    'username' => [
        'default_prefix' => (string) env('HOTSPOT_USERNAME_PREFIX', 'hs'),
        'max_prefix_length' => 16,
        'random_length' => 8,
    ],

    'polling' => [
        /* How often the customer's browser asks for the payment status. */
        'seconds' => max(1, (int) env('HOTSPOT_POLL_SECONDS', 3)),
        /* Ask the payment gateway directly once a payment has waited this long. */
        'gateway_check_seconds' => max(1, (int) env('HOTSPOT_GATEWAY_CHECK_SECONDS', 10)),
        /* Stop polling after this many minutes and offer a manual check. */
        'timeout_minutes' => max(1, (int) env('HOTSPOT_POLL_TIMEOUT_MINUTES', 10)),
    ],

    /* Seconds the credentials stay on screen before the router login is sent. */
    'auto_login_seconds' => max(0, (int) env('HOTSPOT_AUTO_LOGIN_SECONDS', 6)),

    /* Attempts allowed per minute. Customers behind one router share its public IP. */
    'limits' => [
        'pages_per_ip' => (int) env('HOTSPOT_PAGES_PER_IP', 300),
        'status_per_ip' => (int) env('HOTSPOT_STATUS_PER_IP', 1200),
        'login' => [
            'per_ip' => (int) env('HOTSPOT_LOGIN_PER_IP', 60),
            'per_phone' => (int) env('HOTSPOT_LOGIN_PER_PHONE', 10),
            'per_identifier' => (int) env('HOTSPOT_LOGIN_PER_USERNAME', 10),
        ],
        'voucher' => [
            'per_ip' => (int) env('HOTSPOT_VOUCHER_PER_IP', 30),
            'per_identifier' => (int) env('HOTSPOT_VOUCHER_PER_CODE', 5),
        ],
        'purchase' => [
            'per_ip' => (int) env('HOTSPOT_PURCHASE_PER_IP', 30),
            'per_phone' => (int) env('HOTSPOT_PURCHASE_PER_PHONE', 5),
        ],
    ],

    /* Purchases and logins remembered in one browser session. */
    'session_entries' => 10,

];
