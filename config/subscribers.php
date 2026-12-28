<?php

return [

    'account_number' => [
        'sequence' => 'subscriber',
        'prefix' => env('SUBSCRIBER_ACCOUNT_PREFIX', 'SUB-'),
        'padding' => 6,
    ],

    'password_length' => 10,

    'per_page' => 25,

    'recent_extensions' => 10,

    'max_compensation_minutes' => 60 * 24 * 366,

    'profile' => [
        // Rows shown on each page of a subscriber profile tab.
        'per_page' => (int) env('SUBSCRIBER_PROFILE_PER_PAGE', 10),
        'note_max_length' => (int) env('SUBSCRIBER_NOTE_MAX_LENGTH', 2000),
    ],

    'bulk' => [
        // Most subscribers one bulk compensation run may include.
        'max_subscribers' => (int) env('SUBSCRIBER_BULK_MAX', 100),
        // How long a bulk compensation preview stays valid.
        'preview_minutes' => (int) env('SUBSCRIBER_BULK_PREVIEW_MINUTES', 30),
    ],

    'audit' => [
        'per_page' => (int) env('AUDIT_LOG_PER_PAGE', 25),
    ],

    'statement' => [
        // Days shown by default when choosing a statement period.
        'default_days' => (int) env('SUBSCRIBER_STATEMENT_DAYS', 90),
        // Longest period one statement may cover.
        'max_days' => (int) env('SUBSCRIBER_STATEMENT_MAX_DAYS', 366),
        // Most rows listed in each section of a statement.
        'max_rows' => (int) env('SUBSCRIBER_STATEMENT_MAX_ROWS', 500),
    ],

    'bindings' => [
        // Prefix of the comment that marks this platform's IP bindings on a router.
        'comment_prefix' => env('SUBSCRIBER_BINDING_COMMENT_PREFIX', 'macho-billing-binding'),
        'attempts' => (int) env('SUBSCRIBER_BINDING_ATTEMPTS', 3),
        'retry_seconds' => (int) env('SUBSCRIBER_BINDING_RETRY_SECONDS', 30),
        // Check every minute that bindings on routers follow subscriber access.
        'reconcile' => (bool) env('SUBSCRIBER_BINDING_RECONCILE', true),
        'recent_operations' => 5,
    ],

    /*
     * International calling codes used to turn local phone numbers into E.164.
     * Numbers from other countries must be entered with their + prefix.
     */
    'calling_codes' => [
        'AE' => '971', 'AO' => '244', 'AR' => '54', 'AT' => '43', 'AU' => '61',
        'BD' => '880', 'BE' => '32', 'BF' => '226', 'BI' => '257', 'BJ' => '229',
        'BR' => '55', 'BW' => '267', 'CA' => '1', 'CD' => '243', 'CF' => '236',
        'CG' => '242', 'CH' => '41', 'CI' => '225', 'CL' => '56', 'CM' => '237',
        'CN' => '86', 'CO' => '57', 'CV' => '238', 'DE' => '49', 'DJ' => '253',
        'DK' => '45', 'DZ' => '213', 'EG' => '20', 'ER' => '291', 'ES' => '34',
        'ET' => '251', 'FI' => '358', 'FR' => '33', 'GA' => '241', 'GB' => '44',
        'GH' => '233', 'GM' => '220', 'GN' => '224', 'GQ' => '240', 'GW' => '245',
        'ID' => '62', 'IE' => '353', 'IN' => '91', 'IT' => '39', 'JP' => '81',
        'KE' => '254', 'KM' => '269', 'KR' => '82', 'LR' => '231', 'LS' => '266',
        'LY' => '218', 'MA' => '212', 'MG' => '261', 'ML' => '223', 'MR' => '222',
        'MU' => '230', 'MW' => '265', 'MX' => '52', 'MY' => '60', 'MZ' => '258',
        'NA' => '264', 'NE' => '227', 'NG' => '234', 'NL' => '31', 'NO' => '47',
        'NZ' => '64', 'PH' => '63', 'PK' => '92', 'PL' => '48', 'PT' => '351',
        'RW' => '250', 'SA' => '966', 'SC' => '248', 'SD' => '249', 'SE' => '46',
        'SG' => '65', 'SL' => '232', 'SN' => '221', 'SO' => '252', 'SS' => '211',
        'ST' => '239', 'SZ' => '268', 'TD' => '235', 'TG' => '228', 'TH' => '66',
        'TN' => '216', 'TR' => '90', 'TZ' => '255', 'UG' => '256', 'US' => '1',
        'LK' => '94', 'NP' => '977', 'PE' => '51',
        'VN' => '84', 'ZA' => '27', 'ZM' => '260', 'ZW' => '263',
    ],

    /*
     * Allowed lengths of the national part of a number, by calling code.
     * Other calling codes accept 6 to 12 digits.
     */
    'national_lengths' => [
        '256' => [9], '254' => [9], '255' => [9], '250' => [9], '257' => [8],
        '243' => [9], '211' => [9], '251' => [9], '260' => [9], '265' => [9],
        '234' => [8, 9, 10], '233' => [9], '27' => [9], '1' => [10],
    ],

];
