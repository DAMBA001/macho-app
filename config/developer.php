<?php

return [

    'api' => [
        /* Requests allowed per token each minute. */
        'rate_limit_per_minute' => (int) env('DEVELOPER_API_RATE_LIMIT', 120),

        /* Failed token checks allowed per IP address each minute. */
        'failed_auth_per_minute' => (int) env('DEVELOPER_API_FAILED_AUTH_LIMIT', 30),

        'per_page' => 25,
        'max_per_page' => (int) env('DEVELOPER_API_MAX_PER_PAGE', 100),

        /* Active tokens one workspace may hold. */
        'max_tokens' => (int) env('DEVELOPER_MAX_TOKENS', 20),
    ],

    'webhooks' => [
        'max_webhooks' => (int) env('DEVELOPER_MAX_WEBHOOKS', 10),

        /* Ports a webhook URL may use. */
        'allowed_ports' => array_values(array_filter(array_map('intval', explode(',', (string) env('DEVELOPER_WEBHOOK_PORTS', '443,8443'))))),

        'connect_timeout' => 5,
        'timeout' => (int) env('DEVELOPER_WEBHOOK_TIMEOUT', 10),

        'attempts' => (int) env('DEVELOPER_WEBHOOK_ATTEMPTS', 6),

        /* Seconds to wait before each retry. */
        'backoff' => [30, 120, 600, 1800, 3600],

        'retention_days' => (int) env('DEVELOPER_WEBHOOK_RETENTION_DAYS', 30),

        'recent_deliveries' => 25,

        'test_sends_per_minute' => 5,
    ],

];
