<?php

return [

    'dashboard' => [
        /* Seconds between refreshes of the dashboard figures. */
        'poll_seconds' => max(10, (int) env('REPORTING_POLL_SECONDS', 30)),
        'expiring_days' => 7,
    ],

    'analytics' => [
        'default_days' => 30,
        'max_days' => min(1096, max(1, (int) env('REPORTING_MAX_RANGE_DAYS', 366))),
        'top_packages' => 10,
    ],

    'daily_sales' => [
        'enabled' => (bool) env('REPORTING_DAILY_SALES_ENABLED', true),
        /* Default local hour at which the previous day's email is sent. */
        'hour' => min(23, max(0, (int) env('REPORTING_DAILY_SALES_HOUR', 7))),
        'max_recipients' => 50,
    ],

];
