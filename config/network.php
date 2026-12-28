<?php

$development = in_array(env('APP_ENV', 'production'), ['local', 'testing'], true);

return [

    'wireguard' => [
        // "command" manages peers with the wg tool. "fake" is for tests and local development.
        'driver' => env('NETWORK_WIREGUARD_DRIVER', $development ? 'fake' : 'command'),
        'interface' => env('NETWORK_WIREGUARD_INTERFACE', 'wg0'),
        'command' => env('NETWORK_WIREGUARD_COMMAND', 'wg'),
        'timeout' => (int) env('NETWORK_WIREGUARD_TIMEOUT', 10),
        'public_key' => env('NETWORK_WIREGUARD_PUBLIC_KEY'),
        'endpoint_host' => env('NETWORK_WIREGUARD_ENDPOINT_HOST', $development ? 'vpn.example.com' : null),
        'endpoint_port' => (int) env('NETWORK_WIREGUARD_ENDPOINT_PORT', 51820),
        'keepalive' => (int) env('NETWORK_WIREGUARD_KEEPALIVE', 25),
        'mtu' => (int) env('NETWORK_WIREGUARD_MTU', 1420),
    ],

    'tunnel' => [
        // The first host address of this range belongs to the server.
        'range' => env('NETWORK_TUNNEL_RANGE', '10.200.0.0/16'),
    ],

    'setup' => [
        'token_ttl_minutes' => (int) env('NETWORK_SETUP_TOKEN_TTL', 15),
        'base_url' => env('NETWORK_SETUP_BASE_URL'),
        'allow_insecure_url' => (bool) env('NETWORK_SETUP_ALLOW_HTTP', $development),
        'rate_limit_per_minute' => (int) env('NETWORK_SETUP_RATE_LIMIT', 10),
    ],

    'client' => [
        // "api" speaks the RouterOS API over the tunnel. "fake" is for tests and local development.
        'driver' => env('NETWORK_ROUTER_CLIENT', $development ? 'fake' : 'api'),
        'api_port' => (int) env('NETWORK_ROUTER_API_PORT', 8728),
        'connect_timeout' => (int) env('NETWORK_ROUTER_CONNECT_TIMEOUT', 5),
        'timeout' => (int) env('NETWORK_ROUTER_TIMEOUT', 15),
        'max_rows' => (int) env('NETWORK_ROUTER_MAX_ROWS', 5000),
    ],

    'radius' => [
        // Defaults to the server's tunnel address.
        'address' => env('NETWORK_RADIUS_ADDRESS'),
        'auth_port' => (int) env('NETWORK_RADIUS_AUTH_PORT', 1812),
        'accounting_port' => (int) env('NETWORK_RADIUS_ACCOUNTING_PORT', 1813),
        'coa_port' => (int) env('NETWORK_RADIUS_COA_PORT', 3799),
    ],

    'services' => [
        'default_subnet' => env('NETWORK_SERVICE_SUBNET', '10.10.0.0/22'),
        'dns_servers' => env('NETWORK_SERVICE_DNS', '1.1.1.1,8.8.8.8'),
        'max_ports' => 24,
    ],

    'status_checks' => [
        'enabled' => (bool) env('NETWORK_STATUS_CHECKS', true),
    ],

    'operations' => [
        // A queued reboot older than this is dropped instead of running late.
        'reboot_max_age_minutes' => (int) env('NETWORK_REBOOT_MAX_AGE', 10),
        'ntp_servers' => env('NETWORK_NTP_SERVERS', 'pool.ntp.org'),
    ],

    'health' => [
        // Seconds a CPU, memory and uptime reading stays fresh on the router page.
        'cache_seconds' => (int) env('NETWORK_HEALTH_CACHE_SECONDS', 90),
    ],

    'backups' => [
        'disk' => env('NETWORK_BACKUP_DISK', 'local'),
        'max_bytes' => (int) env('NETWORK_BACKUP_MAX_BYTES', 1_000_000),
        'keep' => (int) env('NETWORK_BACKUP_KEEP', 20),
    ],

    'logs' => [
        'limit' => (int) env('NETWORK_LOG_LIMIT', 200),
    ],

    'alerts' => [
        // Minimum minutes between two outage alerts for the same router.
        'cooldown_minutes' => (int) env('NETWORK_ALERT_COOLDOWN', 15),
        'max_recipients' => (int) env('NETWORK_ALERT_MAX_RECIPIENTS', 20),
    ],

    'history' => [
        'limit' => (int) env('NETWORK_HISTORY_LIMIT', 20),
        'retention_days' => (int) env('NETWORK_HISTORY_RETENTION_DAYS', 180),
    ],

    'compensation' => [
        'max_subscribers' => (int) env('NETWORK_COMPENSATION_MAX_SUBSCRIBERS', 500),
        'max_minutes' => (int) env('NETWORK_COMPENSATION_MAX_MINUTES', 60 * 24 * 31),
        'preview_minutes' => (int) env('NETWORK_COMPENSATION_PREVIEW_MINUTES', 30),
    ],

];
