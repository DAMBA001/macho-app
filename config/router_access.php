<?php

$list = fn (string $value): array => array_values(array_filter(array_map('trim', explode(',', $value)), fn (string $item) => $item !== ''));

return [

    /*
     * Private networks the platform may reach routers on, such as a
     * management VPN or WireGuard tunnel range. Loopback, link-local and
     * other reserved ranges stay blocked even when listed here. Inside the
     * WireGuard tunnel range, only the workspace's own tunnel addresses work.
     */
    'allowed_networks' => $list((string) env('MIKROTIK_ALLOWED_NETWORKS', '')),

    /*
     * SSH ports routers may use. Accepts single ports and ranges, e.g. 22,2200-2299.
     */
    'allowed_ports' => $list((string) env('MIKROTIK_ALLOWED_PORTS', '22,2222')),

    'push_rate_limits' => [
        'per_ip' => (int) env('MIKROTIK_PUSH_LIMIT_PER_IP', 120),
        'per_device' => (int) env('MIKROTIK_PUSH_LIMIT_PER_DEVICE', 20),
    ],

];
