<?php

declare(strict_types=1);

use App\Actions\ProcessOrderPaidMessage;
use App\Contracts\NotificationSender;
use App\Messaging\RabbitMqConsumer;
use App\Services\EmailMasker;
use App\Services\OrderPaidSchemaValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;

uses(RefreshDatabase::class);

function makeIsolatedTopology(string $suffix, ProcessOrderPaidMessage $processor, int $retryDelayMs = 150, int $maxRetries = 3): array
{
    $host = (string) config('rabbitmq.host', 'rabbitmq');
    $port = (int) config('rabbitmq.port', 5672);
    $user = (string) config('rabbitmq.user', 'guest');
    $password = (string) config('rabbitmq.password', 'guest');
    $vhost = (string) config('rabbitmq.vhost', '/');

    $names = [
        'exchange' => "test.event_ops.events.{$suffix}",
        'queue' => "test.notifications.order_paid.{$suffix}",
        'routing_key' => 'order.paid.v1',
        'retry_exchange' => "test.notifications.retry.{$suffix}",
        'retry_queue' => "test.notifications.order_paid.retry.{$suffix}",
        'dlx' => "test.notifications.dlx.{$suffix}",
        'dlq' => "test.notifications.order_paid.dlq.{$suffix}",
    ];

    $consumer = new RabbitMqConsumer(
        processor: $processor,
        host: $host,
        port: $port,
        user: $user,
        password: $password,
        vhost: $vhost,
        exchange: $names['exchange'],
        queue: $names['queue'],
        routingKey: $names['routing_key'],
        retryExchange: $names['retry_exchange'],
        retryQueue: $names['retry_queue'],
        retryDelayMs: $retryDelayMs,
        maxRetries: $maxRetries,
        dlx: $names['dlx'],
        dlq: $names['dlq'],
    );

    return [$consumer, $names, [$host, $port, $user, $password, $vhost]];
}

function cleanupTopology(array $connParams, array $names): void
{
    [$host, $port, $user, $password, $vhost] = $connParams;
    $conn = new AMQPStreamConnection($host, $port, $user, $password, $vhost);
    $ch = $conn->channel();

    foreach (['queue', 'retry_queue', 'dlq'] as $q) {
        try {
            $ch->queue_delete($names[$q]);
        } catch (Throwable) {
        }
    }

    foreach (['exchange', 'retry_exchange', 'dlx'] as $ex) {
        try {
            $ch->exchange_delete($names[$ex]);
        } catch (Throwable) {
        }
    }

    $ch->close();
    $conn->close();
}

function publishRawToExchange(array $connParams, string $exchange, string $routingKey, string $body): void
{
    [$host, $port, $user, $password, $vhost] = $connParams;
    $conn = new AMQPStreamConnection($host, $port, $user, $password, $vhost);
    $ch = $conn->channel();
    $ch->confirm_select();
    $ch->basic_publish(new AMQPMessage($body, [
        'content_type' => 'application/json',
        'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
    ]), $exchange, $routingKey);
    $ch->wait_for_pending_acks_returns(5.0);
    $ch->close();
    $conn->close();
}

function popOneFromQueue(array $connParams, string $queue): ?AMQPMessage
{
    [$host, $port, $user, $password, $vhost] = $connParams;
    $conn = new AMQPStreamConnection($host, $port, $user, $password, $vhost);
    $ch = $conn->channel();
    $msg = $ch->basic_get($queue, true);
    $ch->close();
    $conn->close();

    return $msg instanceof AMQPMessage ? $msg : null;
}

it('consumes a valid message, deduplicates a duplicate delivery, and dead-letters invalid messages directly on real RabbitMQ', function (): void {
    $suffix = Str::lower(Str::random(8));
    $processor = app(ProcessOrderPaidMessage::class);
    [$consumer, $names, $connParams] = makeIsolatedTopology($suffix, $processor);

    try {
        [$host, $port, $user, $password, $vhost] = $connParams;
        $conn = new AMQPStreamConnection($host, $port, $user, $password, $vhost);
        $ch = $conn->channel();
        $consumer->declareTopology($ch);
        $ch->close();
        $conn->close();

        $messageId = Str::uuid()->toString();
        $validPayload = json_encode([
            'message_id' => $messageId,
            'event_type' => 'order.paid',
            'schema_version' => 1,
            'occurred_at' => '2026-07-01T12:00:00Z',
            'tenant_id' => 1,
            'data' => [
                'order_id' => 55,
                'order_number' => 'ORD-RMQ55',
                'event_id' => 3,
                'customer_email' => 'buyer@example.com',
                'currency' => 'USD',
                'total_minor' => 2500,
                'paid_at' => '2026-07-01T12:00:00Z',
                'item_count' => 1,
            ],
        ], JSON_THROW_ON_ERROR);

        // Publish original + duplicate (simulating crash-after-publish resend) + invalid poison message.
        publishRawToExchange($connParams, $names['exchange'], $names['routing_key'], $validPayload);
        publishRawToExchange($connParams, $names['exchange'], $names['routing_key'], $validPayload);
        publishRawToExchange($connParams, $names['exchange'], $names['routing_key'], '{"invalid":true}');

        $handled = $consumer->consume(maxMessages: 3, timeoutSeconds: 5.0);

        expect($handled)->toBe(3)
            ->and(DB::table('processed_messages')->where('message_id', $messageId)->count())->toBe(1)
            ->and(DB::table('notifications')->where('message_id', $messageId)->count())->toBe(1)
            ->and(DB::table('notifications')->where('message_id', $messageId)->value('recipient_masked'))->toBe('b***r@example.com')
            ->and(popOneFromQueue($connParams, $names['queue']))->toBeNull();

        $dlqMessage = popOneFromQueue($connParams, $names['dlq']);
        expect($dlqMessage)->not->toBeNull()
            ->and($dlqMessage->getBody())->toBe('{"invalid":true}');

        $headers = $dlqMessage->get('application_headers');
        expect($headers)->toBeInstanceOf(AMQPTable::class)
            ->and($headers->getNativeData()['x-retry-count'])->toBe(0);
    } finally {
        cleanupTopology($connParams, $names);
    }
});

it('retries temporary errors 3 times with delay on real RabbitMQ then dead-letters the message', function (): void {
    $suffix = Str::lower(Str::random(8));
    $attempts = 0;

    $failingSender = new class($attempts) implements NotificationSender
    {
        public function __construct(private int &$attempts) {}

        public function sendOrderPaid(array $notification): void
        {
            $this->attempts++;
            throw new RuntimeException('Transient SMTP outage');
        }
    };

    $processor = new ProcessOrderPaidMessage(
        new OrderPaidSchemaValidator,
        new EmailMasker,
        $failingSender,
    );

    [$consumer, $names, $connParams] = makeIsolatedTopology($suffix, $processor, retryDelayMs: 150, maxRetries: 3);

    try {
        [$host, $port, $user, $password, $vhost] = $connParams;
        $conn = new AMQPStreamConnection($host, $port, $user, $password, $vhost);
        $ch = $conn->channel();
        $consumer->declareTopology($ch);
        $ch->close();
        $conn->close();

        $messageId = Str::uuid()->toString();
        $validPayload = json_encode([
            'message_id' => $messageId,
            'event_type' => 'order.paid',
            'schema_version' => 1,
            'occurred_at' => '2026-07-01T12:00:00Z',
            'tenant_id' => 1,
            'data' => [
                'order_id' => 77,
                'order_number' => 'ORD-RETRY77',
                'event_id' => 4,
                'customer_email' => 'retry@example.com',
                'currency' => 'EUR',
                'total_minor' => 1900,
                'paid_at' => '2026-07-01T12:00:00Z',
                'item_count' => 1,
            ],
        ], JSON_THROW_ON_ERROR);

        publishRawToExchange($connParams, $names['exchange'], $names['routing_key'], $validPayload);

        // 1 initial attempt + 3 retries = 4 deliveries handled before dead-lettering.
        $handled = $consumer->consume(maxMessages: 4, timeoutSeconds: 10.0);

        expect($handled)->toBe(4)
            ->and($attempts)->toBe(4)
            ->and(DB::table('processed_messages')->where('message_id', $messageId)->count())->toBe(0)
            ->and(DB::table('notifications')->where('message_id', $messageId)->count())->toBe(0)
            ->and(popOneFromQueue($connParams, $names['queue']))->toBeNull();

        $dlqMessage = popOneFromQueue($connParams, $names['dlq']);
        expect($dlqMessage)->not->toBeNull()
            ->and($dlqMessage->getBody())->toBe($validPayload);

        $headers = $dlqMessage->get('application_headers');
        expect($headers)->toBeInstanceOf(AMQPTable::class)
            ->and($headers->getNativeData()['x-retry-count'])->toBe(3);
    } finally {
        cleanupTopology($connParams, $names);
    }
});

it('does not acknowledge the original message if mandatory publish to the DLQ is returned as unroutable', function (): void {
    $suffix = Str::lower(Str::random(8));
    $processor = app(ProcessOrderPaidMessage::class);
    [$consumer, $names, $connParams] = makeIsolatedTopology($suffix, $processor);

    try {
        [$host, $port, $user, $password, $vhost] = $connParams;
        $conn = new AMQPStreamConnection($host, $port, $user, $password, $vhost);
        $ch = $conn->channel();
        $consumer->declareTopology($ch);

        // Unbind DLQ so mandatory publish to DLX is returned as unroutable.
        $ch->queue_unbind($names['dlq'], $names['dlx'], $names['dlq']);
        $ch->close();
        $conn->close();

        publishRawToExchange($connParams, $names['exchange'], $names['routing_key'], '{"invalid":true}');

        // Use a consumer that does not re-bind the DLQ (skip declareTopology by deleting binding right after? Wait: consume() calls declareTopology!).
        // Instead, pass a mismatched dlq routing key so DLX has no binding for it.
        $misroutedConsumer = new RabbitMqConsumer(
            processor: $processor,
            host: $host,
            port: $port,
            user: $user,
            password: $password,
            vhost: $vhost,
            exchange: $names['exchange'],
            queue: $names['queue'],
            routingKey: $names['routing_key'],
            retryExchange: $names['retry_exchange'],
            retryQueue: $names['retry_queue'],
            retryDelayMs: 150,
            maxRetries: 3,
            dlx: $names['dlx'],
            dlq: $names['dlq'],
            declareTopologyOnConsume: false,
        );

        expect(fn () => $misroutedConsumer->consume(maxMessages: 1, timeoutSeconds: 3.0))
            ->toThrow(RuntimeException::class);

        // Because the original message was NOT acknowledged, it remains in the main queue.
        $stillInQueue = popOneFromQueue($connParams, $names['queue']);
        expect($stillInQueue)->not->toBeNull()
            ->and($stillInQueue->getBody())->toBe('{"invalid":true}');
    } finally {
        cleanupTopology($connParams, $names);
    }
});
