<?php

return [
    'cache_store' => env('MAIL_DELIVERY_CACHE_STORE', 'redis'),
    'smtp_account' => env('MAIL_DELIVERY_ACCOUNT'),
    'smtp_per_minute' => (int) env('MAIL_DELIVERY_PER_MINUTE', 25),
    'smtp_timeout' => (int) env('MAIL_DELIVERY_SMTP_TIMEOUT', 20),
    'payload_days' => (int) env('MAIL_DELIVERY_PAYLOAD_DAYS', 30),
    'provider' => env('MAIL_DELIVERY_PROVIDER'),
    'mailjet_webhook_user' => env('MAILJET_WEBHOOK_USER', 'mailjet'),
    'mailjet_webhook_password' => env('MAILJET_WEBHOOK_PASSWORD'),
    'exchange_bounce' => [
        'tenant_id' => env('EXCHANGE_BOUNCE_TENANT_ID'),
        'client_id' => env('EXCHANGE_BOUNCE_CLIENT_ID'),
        'client_secret' => env('EXCHANGE_BOUNCE_CLIENT_SECRET'),
        'mailbox' => env('EXCHANGE_BOUNCE_MAILBOX'),
    ],
];
