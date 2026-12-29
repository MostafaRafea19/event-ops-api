<?php

declare(strict_types=1);

return [
    'rabbitmq' => [
        'host' => env('RABBITMQ_HOST', 'rabbitmq'),
        'port' => (int) env('RABBITMQ_PORT', 5672),
        'user' => env('RABBITMQ_USER', 'guest'),
        'password' => env('RABBITMQ_PASSWORD', 'guest'),
        'vhost' => env('RABBITMQ_VHOST', '/'),
        'exchange' => env('RABBITMQ_EXCHANGE', 'event_ops.events'),
        'tls' => filter_var(env('RABBITMQ_TLS', false), FILTER_VALIDATE_BOOL),
        'tls_verify_peer' => filter_var(env('RABBITMQ_TLS_VERIFY_PEER', true), FILTER_VALIDATE_BOOL),
        'confirm_timeout_seconds' => (float) env('RABBITMQ_CONFIRM_TIMEOUT_SECONDS', 5.0),
    ],
    'relay' => [
        'batch_size' => (int) env('OUTBOX_RELAY_BATCH_SIZE', 50),
        'lease_seconds' => (int) env('OUTBOX_RELAY_LEASE_SECONDS', 30),
        'sleep_seconds' => (int) env('OUTBOX_RELAY_SLEEP_SECONDS', 1),
    ],
];
