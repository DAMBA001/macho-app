<?php

return [

    'per_page' => 25,

    /* Name of the per-account number sequence used for invoices. */
    'sequence' => 'invoice',

    'number_padding' => 6,

    /* Defaults for workspaces that have not saved their own settings. */
    'defaults' => [
        'prefix' => env('INVOICING_PREFIX', 'INV-'),
        'tax_rate_bps' => (int) env('INVOICING_TAX_RATE_BPS', 0),
        'due_days' => (int) env('INVOICING_DUE_DAYS', 7),
        'recurring_enabled' => (bool) env('INVOICING_RECURRING_ENABLED', true),
        'recurring_lead_days' => (int) env('INVOICING_RECURRING_LEAD_DAYS', 5),
    ],

    'max_lead_days' => 30,

    'max_due_days' => 90,

    'max_lines' => 50,

    'max_quantity' => 10000,

    /* Largest invoice total in minor units. */
    'max_total_minor' => (int) env('INVOICING_MAX_TOTAL_MINOR', 1_000_000_000),

    'schedule' => [
        'recurring' => (bool) env('INVOICING_SCHEDULE_RECURRING', true),
        'overdue' => (bool) env('INVOICING_SCHEDULE_OVERDUE', true),
    ],

    'pdf' => [
        'paper' => 'A4',
        'logo_max_pixels' => 400,
    ],

];
