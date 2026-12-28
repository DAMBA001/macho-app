<?php

$development = in_array(env('APP_ENV', 'production'), ['local', 'testing'], true);

return [

    'per_page' => 25,

    'disconnect' => [
        // "udp" sends RADIUS Disconnect-Requests. "fake" is for tests and local development.
        'driver' => env('SESSIONS_DISCONNECT_DRIVER', $development ? 'fake' : 'udp'),
        'timeout' => (float) env('SESSIONS_DISCONNECT_TIMEOUT', 2),
        'attempts' => (int) env('SESSIONS_DISCONNECT_ATTEMPTS', 2),
        // Defaults to the RADIUS address the routers know. "auto" lets the system choose.
        'bind_address' => env('SESSIONS_DISCONNECT_BIND_ADDRESS'),
        'message_authenticator' => (bool) env('SESSIONS_DISCONNECT_MESSAGE_AUTHENTICATOR', false),
    ],

    'expiry' => [
        'enabled' => (bool) env('SESSIONS_EXPIRY_ENABLED', true),
        // Older expiries are still cut off, but no SubscriberExpired event is sent for them.
        'notify_within_hours' => (int) env('SESSIONS_EXPIRY_NOTIFY_WITHIN_HOURS', 24),
    ],

    'resume' => [
        'enabled' => (bool) env('SESSIONS_RESUME_ENABLED', true),
    ],

    'refusals' => [
        'hours' => 24,
        'limit' => 20,
    ],

];
