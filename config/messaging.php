<?php

return [

    'per_page' => 25,

    /* Longest SMS body accepted, about six GSM segments. */
    'max_body_length' => 918,

    /*
     * Africa's Talking sandbox. Credentials saved on an account's integration
     * win over these. With neither, the local simulator is used outside production.
     */
    'africastalking' => [
        'endpoint' => 'https://api.sandbox.africastalking.com/version1/messaging',
        'username' => env('MESSAGING_AFRICASTALKING_USERNAME', 'sandbox'),
        'api_key' => env('MESSAGING_AFRICASTALKING_API_KEY'),
        'sender_id' => env('MESSAGING_AFRICASTALKING_SENDER_ID'),
        'timeout' => (int) env('MESSAGING_AFRICASTALKING_TIMEOUT', 15),
    ],

    'reminders' => [
        'enabled' => (bool) env('MESSAGING_REMINDERS_ENABLED', true),
        /* Used when an account has no reminder_hours setting. 0 turns reminders off. */
        'default_hours' => (int) env('MESSAGING_REMINDER_HOURS', 24),
        'max_hours' => 24 * 30,
        'cron' => env('MESSAGING_REMINDER_CRON', '*/15 * * * *'),
    ],

    'callbacks' => [
        'rate_limit_per_minute' => (int) env('MESSAGING_CALLBACK_RATE_LIMIT', 300),
    ],

    'test_sends_per_minute' => 5,

    'compose' => [
        /* Most subscribers one composed message can go to. */
        'max_recipients' => (int) env('MESSAGING_MAX_RECIPIENTS', 200),
        /* Subscribers listed at a time in the recipient picker. */
        'search_limit' => 50,
        'sends_per_minute' => (int) env('MESSAGING_SENDS_PER_MINUTE', 10),
    ],

    /*
     * Default SMS templates. Accounts override them in message_templates.
     * Variables are written as {{variable}}.
     */
    'templates' => [
        'payment_received' => [
            'label' => 'Payment received',
            'description' => 'Sent when a payment for a subscriber is confirmed.',
            'body' => '{{company}}: Hi {{name}}, we received your payment of {{amount}}. Account {{account_number}}. Service valid until {{expires_at}}.',
            'variables' => ['amount', 'reference'],
        ],
        'voucher_issued' => [
            'label' => 'Voucher issued',
            'description' => 'Sent when a voucher is redeemed by a subscriber.',
            'body' => '{{company}}: Voucher {{voucher_code}} for {{package}} is on account {{account_number}}. Service valid until {{expires_at}}.',
            'variables' => ['voucher_code'],
        ],
        'expiry_reminder' => [
            'label' => 'Expiry reminder',
            'description' => 'Sent before a subscriber\'s service expires.',
            'body' => '{{company}}: Hi {{name}}, your {{package}} service expires on {{expires_at}}. Renew account {{account_number}} to stay connected.',
            'variables' => [],
        ],
        'expired' => [
            'label' => 'Expired',
            'description' => 'Sent when a subscriber\'s service has expired.',
            'body' => '{{company}}: Hi {{name}}, your {{package}} service has expired. Renew account {{account_number}} to reconnect.',
            'variables' => [],
        ],
        'invoice_issued' => [
            'label' => 'Invoice issued',
            'description' => 'Sent when an invoice is issued to a subscriber.',
            'body' => '{{company}}: Hi {{name}}, invoice {{invoice_number}} for {{amount}} is due {{due_at}}. Account {{account_number}}.',
            'variables' => ['invoice_number', 'amount', 'due_at'],
        ],
        'credentials' => [
            'label' => 'Credentials',
            'description' => 'Sent when staff send a subscriber their login details.',
            'body' => '{{company}}: Your login details. Username: {{username}} Password: {{password}}',
            'variables' => ['password'],
        ],
        'payment_instructions' => [
            'label' => 'Payment instructions',
            'description' => 'Sent when staff send a subscriber instructions for paying. Add your payment details here.',
            'body' => '{{company}}: Hi {{name}}, pay {{amount}} for {{package}} using account number {{account_number}}.',
            'variables' => ['amount'],
        ],
    ],

    'common_variables' => ['company', 'name', 'account_number', 'username', 'package', 'expires_at', 'support_phone'],

    'variable_labels' => [
        'company' => 'Your business name',
        'name' => 'Subscriber name',
        'account_number' => 'Subscriber account number',
        'username' => 'Subscriber username',
        'package' => 'Package name',
        'expires_at' => 'Service expiry date and time',
        'support_phone' => 'Your support phone number',
        'amount' => 'Amount',
        'reference' => 'Payment reference',
        'voucher_code' => 'Voucher code',
        'password' => 'Subscriber password',
        'invoice_number' => 'Invoice number',
        'due_at' => 'Invoice due date',
    ],

];
