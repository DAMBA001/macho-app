<?php

return [

    'defaults' => [
        'country_code' => 'UG',
        'timezone' => 'Africa/Kampala',
        'currency' => 'UGX',
    ],

    /*
     * Number of minor-unit digits per ISO 4217 currency. Currencies not
     * listed here use two digits.
     */
    'currency_exponents' => [
        'UGX' => 0,
        'RWF' => 0,
        'BIF' => 0,
        'XOF' => 0,
        'XAF' => 0,
        'GNF' => 0,
        'JPY' => 0,
        'KES' => 2,
        'TZS' => 2,
        'USD' => 2,
    ],

    /*
     * Registered provider adapters. Keys are stored in integrations.provider.
     * Values are classes implementing the matching contract.
     */
    'payment_gateways' => [],

    'message_gateways' => [],

    'queues' => [
        'default' => 'default',
        'payments' => 'payments',
        'network' => 'network',
        'messaging' => 'messaging',
    ],

    'radius' => [
        'interim_seconds' => 300,
        'stale_after_missed_updates' => 4,
    ],

    'retention_days' => [
        'network_sessions' => 365,
        'access_attempts' => 90,
        'messages' => 365,
        'audit_logs' => 1095,
        'ledger_entries' => 1095,
    ],

];
