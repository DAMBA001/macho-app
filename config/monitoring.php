<?php

return [
    'per_page' => 25,

    /*
     * Days of monitoring history to keep. Set a value to 0 to keep that data forever.
     */
    'retention' => [
        'scan_results' => (int) env('RETENTION_SCAN_RESULTS_DAYS', 90),
        'events' => (int) env('RETENTION_EVENTS_DAYS', 180),
        'push_snapshots' => (int) env('RETENTION_PUSH_SNAPSHOTS_DAYS', 30),
        'pull_runs' => (int) env('RETENTION_PULL_RUNS_DAYS', 90),
        'faults' => (int) env('RETENTION_FAULTS_DAYS', 365),
        'fault_alert_deliveries' => (int) env('RETENTION_FAULT_ALERT_DELIVERIES_DAYS', 90),
        'scan_attempts' => (int) env('RETENTION_SCAN_ATTEMPTS_DAYS', 90),
        'device_observations' => (int) env('RETENTION_DEVICE_OBSERVATIONS_DAYS', 180),
    ],

    'trial_days' => (int) env('PLATFORM_TRIAL_DAYS', 30),
];
