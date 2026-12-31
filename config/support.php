<?php

return [

    'per_page' => 25,

    'tickets' => [
        'sequence' => 'ticket',
        'prefix' => 'TKT-',
        'padding' => 6,

        /* Suggested categories. Other values up to 32 characters are kept as given. */
        'categories' => [
            'connectivity' => 'Connectivity',
            'speed' => 'Speed',
            'billing' => 'Billing',
            'installation' => 'Installation',
            'equipment' => 'Equipment',
            'account' => 'Account',
            'other' => 'Other',
        ],

        /* Give new tickets without a due date one based on their priority. */
        'default_due_dates' => (bool) env('SUPPORT_DEFAULT_DUE_DATES', true),

        'due_hours' => [
            'urgent' => (int) env('SUPPORT_DUE_HOURS_URGENT', 4),
            'high' => (int) env('SUPPORT_DUE_HOURS_HIGH', 12),
            'normal' => (int) env('SUPPORT_DUE_HOURS_NORMAL', 24),
            'low' => (int) env('SUPPORT_DUE_HOURS_LOW', 72),
        ],
    ],

    'leads' => [
        'sources' => ['Walk-in', 'Referral', 'Phone call', 'Website', 'Social media', 'Field sales', 'Other'],
    ],

    'max_text' => 5000,

    /* Most subscribers offered in a picker. */
    'subscriber_options' => 500,

];
