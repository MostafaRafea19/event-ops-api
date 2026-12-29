<?php

declare(strict_types=1);

return [
    'host' => env('RABBITMQ_HOST', 'rabbitmq'),
    'port' => (int) env('RABBITMQ_PORT', 5672),
    'user' => env('RABBITMQ_USER', 'guest'),
    'password' => env('RABBITMQ_PASSWORD', 'guest'),
    'vhost' => env('RABBITMQ_VHOST', '/'),
    'exchange' => env('RABBITMQ_EXCHANGE', 'event_ops.events'),
    'queue' => env('RABBITMQ_QUEUE', 'notifications.order_paid'),
    'routing_key' => env('RABBITMQ_ROUTING_KEY', 'order.paid.v1'),
    'retry_exchange' => env('RABBITMQ_RETRY_EXCHANGE', 'notifications.retry'),
    'retry_queue' => env('RABBITMQ_RETRY_QUEUE', 'notifications.order_paid.retry'),
    'retry_delay_ms' => (int) env('RABBITMQ_RETRY_DELAY_MS', 5000),
    'max_retries' => (int) env('RABBITMQ_MAX_RETRIES', 3),
    'dlx' => env('RABBITMQ_DLX', 'notifications.dlx'),
    'dlq' => env('RABBITMQ_DLQ', 'notifications.order_paid.dlq'),
];
