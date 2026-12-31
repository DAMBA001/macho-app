<?php

return [

    'per_page' => 25,

    /* How often the payment pages reload their data, in seconds. */
    'refresh_seconds' => (int) env('PAYMENTS_REFRESH_SECONDS', 15),

    /* Largest accepted payment in minor units. */
    'max_amount_minor' => (int) env('PAYMENTS_MAX_AMOUNT_MINOR', 1_000_000_000),

    'receipt' => [
        'sequence' => 'payment_receipt',
        'prefix' => env('PAYMENTS_RECEIPT_PREFIX', 'RCT-'),
        'padding' => 6,
    ],

    'polling' => [
        'enabled' => (bool) env('PAYMENTS_POLLING_ENABLED', true),
        'min_age_seconds' => (int) env('PAYMENTS_POLL_MIN_AGE_SECONDS', 30),
        'interval_seconds' => (int) env('PAYMENTS_POLL_INTERVAL_SECONDS', 60),
        'max_age_hours' => (int) env('PAYMENTS_POLL_MAX_AGE_HOURS', 24),
        'batch' => (int) env('PAYMENTS_POLL_BATCH', 200),
    ],

    'callbacks' => [
        'per_ip_per_minute' => (int) env('PAYMENTS_CALLBACK_PER_IP', 120),
        'per_key_per_minute' => (int) env('PAYMENTS_CALLBACK_PER_KEY', 120),
    ],

    'iotec' => [
        'auth_url' => env('IOTEC_AUTH_URL', 'https://id.iotec.io/connect/token'),
        'base_url' => env('IOTEC_BASE_URL', 'https://pay.iotec.io/api'),
        'client_id' => env('IOTEC_CLIENT_ID'),
        'client_secret' => env('IOTEC_CLIENT_SECRET'),
        'wallet_id' => env('IOTEC_WALLET_ID'),
        'callback_secret' => env('IOTEC_CALLBACK_SECRET'),
        'callback_header' => 'X-Callback-Secret',
        /* iOtec's test currency. Sandbox collections are always sent in it. */
        'sandbox_currency' => 'ITX',
        'currencies' => ['UGX'],
        'min_amount' => 500,
        'max_amount' => 2_000_000,
        'timeout' => (int) env('IOTEC_TIMEOUT', 15),
    ],

    'simulator' => [
        'failing_suffix' => '0000',
        'auto_settle' => (bool) env('PAYMENTS_SIMULATOR_AUTO_SETTLE', true),
        'settle_after_seconds' => (int) env('PAYMENTS_SIMULATOR_DELAY_SECONDS', 5),
        'signature_header' => 'X-Simulator-Signature',
    ],

    /* Calling codes used to turn local payer numbers into E.164. */
    'calling_codes' => [
        'UG' => '256', 'KE' => '254', 'TZ' => '255', 'RW' => '250', 'BI' => '257',
        'CD' => '243', 'SS' => '211', 'ET' => '251', 'ZM' => '260', 'MW' => '265',
        'NG' => '234', 'GH' => '233', 'ZA' => '27',
    ],

];
