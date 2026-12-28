<?php

return [

    /* Public address of the customer portal. Falls back to APP_URL. */
    'url' => env('PORTAL_URL'),

    /* Whether a workspace's portal is on before staff choose otherwise. */
    'enabled_by_default' => (bool) env('PORTAL_ENABLED_BY_DEFAULT', true),

    /* Minutes a portal sign-in lasts before the subscriber signs in again. */
    'session_minutes' => max(5, (int) env('PORTAL_SESSION_MINUTES', 480)),

    'polling' => [
        'seconds' => max(1, (int) env('PORTAL_POLL_SECONDS', 3)),
        /* Ask the payment gateway directly once a payment has waited this long. */
        'gateway_check_seconds' => max(1, (int) env('PORTAL_GATEWAY_CHECK_SECONDS', 10)),
        'timeout_minutes' => max(1, (int) env('PORTAL_POLL_TIMEOUT_MINUTES', 10)),
    ],

    /* A pending portal payment younger than this is reused instead of starting another. */
    'pending_payment_minutes' => max(1, (int) env('PORTAL_PENDING_PAYMENT_MINUTES', 5)),

    'usage_sessions' => max(1, (int) env('PORTAL_USAGE_SESSIONS', 50)),

    'per_page' => 15,

    'tickets' => [
        'subject_max' => 150,
        'body_max' => 5000,
    ],

    /* Attempts allowed within each action's window. */
    'limits' => [
        'pages_per_ip' => (int) env('PORTAL_PAGES_PER_IP', 300),
        'status_per_ip' => (int) env('PORTAL_STATUS_PER_IP', 1200),
        'login' => [
            'decay' => (int) env('PORTAL_LOGIN_DECAY_SECONDS', 300),
            'per_ip' => (int) env('PORTAL_LOGIN_PER_IP', 30),
            'per_identifier' => (int) env('PORTAL_LOGIN_PER_USERNAME', 8),
        ],
        'voucher' => [
            'decay' => (int) env('PORTAL_VOUCHER_DECAY_SECONDS', 300),
            'per_ip' => (int) env('PORTAL_VOUCHER_PER_IP', 20),
            'per_subscriber' => (int) env('PORTAL_VOUCHER_PER_SUBSCRIBER', 8),
            'per_identifier' => (int) env('PORTAL_VOUCHER_PER_CODE', 5),
        ],
        'payment' => [
            'decay' => 60,
            'per_ip' => (int) env('PORTAL_PAYMENT_PER_IP', 20),
            'per_subscriber' => (int) env('PORTAL_PAYMENT_PER_SUBSCRIBER', 5),
            'per_identifier' => (int) env('PORTAL_PAYMENT_PER_PHONE', 5),
        ],
        'ticket' => [
            'decay' => 60,
            'per_subscriber' => (int) env('PORTAL_TICKET_PER_SUBSCRIBER', 6),
        ],
        'action' => [
            'decay' => 60,
            'per_subscriber' => (int) env('PORTAL_ACTION_PER_SUBSCRIBER', 20),
        ],
    ],

];
