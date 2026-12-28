<?php

$interim = max(60, (int) env('RADIUS_INTERIM_SECONDS', 300));

return [

    'bridge' => [
        // Shared secret FreeRADIUS uses to call /api/radius. Requests are refused while it is empty.
        'secret' => env('RADIUS_BRIDGE_SECRET'),
        // Optional comma-separated list of addresses or CIDR ranges allowed to call the bridge.
        'allowed_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('RADIUS_BRIDGE_ALLOWED_IPS', ''))))),
        'failed_attempts_per_minute' => (int) env('RADIUS_BRIDGE_FAILED_ATTEMPTS', 30),
    ],

    // Seconds between accounting updates, by package type. RouterOS needs at least 60.
    'interim_seconds' => [
        'default' => $interim,
        'pppoe' => (int) env('RADIUS_INTERIM_PPPOE', $interim),
        'hotspot' => (int) env('RADIUS_INTERIM_HOTSPOT', 120),
        'data_bundle' => (int) env('RADIUS_INTERIM_DATA_BUNDLE', 60),
        'trial' => (int) env('RADIUS_INTERIM_TRIAL', 60),
        'tv' => (int) env('RADIUS_INTERIM_TV', $interim),
    ],

    'stale' => [
        'enabled' => (bool) env('RADIUS_STALE_CLEANUP', true),
        'missed_updates' => (int) env('RADIUS_STALE_MISSED_UPDATES', 4),
    ],

    // Refuse a login on a router other than the one assigned to the subscriber.
    'enforce_assigned_router' => (bool) env('RADIUS_ENFORCE_ASSIGNED_ROUTER', true),

];
