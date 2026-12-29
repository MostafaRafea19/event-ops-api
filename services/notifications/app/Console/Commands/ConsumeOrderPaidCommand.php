<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\ProcessOrderPaidMessage;
use App\Messaging\RabbitMqConsumer;
use Illuminate\Console\Command;

final class ConsumeOrderPaidCommand extends Command
{
    protected $signature = 'notifications:consume
        {--max-messages= : Stop after handling N messages}
        {--timeout=0 : Stop after N seconds (0 = run indefinitely)}';

    protected $description = 'Consume order.paid events from RabbitMQ with manual ACK, retries, and DLQ';

    public function handle(ProcessOrderPaidMessage $processor): int
    {
        $maxOption = $this->option('max-messages');
        $timeoutOption = $this->option('timeout');

        $maxMessages = is_numeric($maxOption) ? (int) $maxOption : null;
        $timeout = is_numeric($timeoutOption) ? (float) $timeoutOption : 0.0;

        $consumer = new RabbitMqConsumer(
            processor: $processor,
            host: (string) config('rabbitmq.host', 'rabbitmq'),
            port: (int) config('rabbitmq.port', 5672),
            user: (string) config('rabbitmq.user', 'guest'),
            password: (string) config('rabbitmq.password', 'guest'),
            vhost: (string) config('rabbitmq.vhost', '/'),
            exchange: (string) config('rabbitmq.exchange', 'event_ops.events'),
            queue: (string) config('rabbitmq.queue', 'notifications.order_paid'),
            routingKey: (string) config('rabbitmq.routing_key', 'order.paid.v1'),
            retryExchange: (string) config('rabbitmq.retry_exchange', 'notifications.retry'),
            retryQueue: (string) config('rabbitmq.retry_queue', 'notifications.order_paid.retry'),
            retryDelayMs: (int) config('rabbitmq.retry_delay_ms', 5000),
            maxRetries: (int) config('rabbitmq.max_retries', 3),
            dlx: (string) config('rabbitmq.dlx', 'notifications.dlx'),
            dlq: (string) config('rabbitmq.dlq', 'notifications.order_paid.dlq'),
            useTls: (bool) config('rabbitmq.tls', false),
            tlsVerifyPeer: (bool) config('rabbitmq.tls_verify_peer', true),
        );

        $handled = $consumer->consume($maxMessages, $timeout);
        $this->info("Handled {$handled} message(s).");

        return self::SUCCESS;
    }
}
