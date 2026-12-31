<?php

return [

    'per_page' => 25,

    /* Largest number of vouchers one batch can hold. */
    'max_batch_size' => (int) env('VOUCHERS_MAX_BATCH_SIZE', 500),

    /* Length of the random part of a code. Prefix and random part together stay within 32 characters. */
    'min_code_length' => (int) env('VOUCHERS_MIN_CODE_LENGTH', 6),
    'default_code_length' => 8,
    'max_code_length' => 32,
    'max_prefix_length' => 8,

    /* Look-alike characters (0, O, 1, I, L) are left out. */
    'alphabets' => [
        'alphanumeric' => 'ABCDEFGHJKMNPQRSTUVWXYZ23456789',
        'numeric' => '23456789',
    ],

    /* Name given to the hotspot subscriber created when a voucher is redeemed on its own. */
    'subscriber_name' => 'Voucher customer',

    'expiry' => [
        'enabled' => (bool) env('VOUCHERS_EXPIRY_ENABLED', true),
        'cron' => env('VOUCHERS_EXPIRY_CRON', '*/5 * * * *'),
    ],

    'sms' => [
        'per_minute' => (int) env('VOUCHERS_SMS_PER_MINUTE', 20),
        /* Placeholders: {company}, {package}, {code}, {expires_at}. */
        'body' => '{company}: Your {package} voucher code is {code}.',
        'expiry_suffix' => ' Use it before {expires_at}.',
    ],

];
