<?php

return [

    'per_page' => 25,

    /* Largest single amount in minor units. */
    'max_amount_minor' => (int) env('OPERATIONS_MAX_AMOUNT_MINOR', 1_000_000_000_000),

    'expenses' => [
        'categories' => [
            'bandwidth' => 'Bandwidth',
            'equipment' => 'Equipment',
            'installation' => 'Installation',
            'maintenance' => 'Maintenance',
            'power' => 'Power',
            'rent' => 'Rent',
            'salaries' => 'Salaries',
            'transport' => 'Transport',
            'marketing' => 'Marketing',
            'taxes' => 'Taxes and licences',
            'software' => 'Software and services',
            'other' => 'Other',
        ],

        'methods' => [
            'cash' => 'Cash',
            'mobile_money' => 'Mobile money',
            'bank' => 'Bank transfer',
            'card' => 'Card',
            'other' => 'Other',
        ],

        'receipts' => [
            /* Private disk registered by OperationsServiceProvider. */
            'disk' => 'operations',
            'root' => env('OPERATIONS_RECEIPT_PATH', storage_path('app/operations')),
            'max_kilobytes' => (int) env('OPERATIONS_RECEIPT_MAX_KB', 5120),
            'types' => [
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/webp' => 'webp',
                'application/pdf' => 'pdf',
            ],
        ],
    ],

    'equipment' => [
        'types' => [
            'router' => 'Router',
            'cpe' => 'CPE',
            'access_point' => 'Access point',
            'onu' => 'ONU',
            'switch' => 'Switch',
            'antenna' => 'Antenna',
            'power' => 'Power supply',
            'cable' => 'Cable',
            'other' => 'Other',
        ],

        'warranty_warning_days' => (int) env('OPERATIONS_WARRANTY_WARNING_DAYS', 30),

        /* Subscribers offered as suggestions when assigning equipment. */
        'subscriber_suggestions' => 500,
    ],

];
