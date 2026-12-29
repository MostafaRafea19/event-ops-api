<?php

declare(strict_types=1);

use App\Modules\Catalog\Enums\EventStatus;
use App\Modules\Catalog\Models\Event;
use App\Modules\Catalog\Models\TicketType;
use App\Modules\Integration\Actions\RelayOutboxBatch;
use App\Modules\Integration\Enums\OutboxStatus;
use App\Modules\Integration\Models\OutboxMessage;
use App\Modules\Integration\Publishers\RabbitMqPublisher;
use App\Modules\Ordering\Actions\PlaceOrderHold;
use App\Modules\Ordering\DTOs\OrderLineInput;
use App\Modules\Ordering\DTOs\PlaceOrderHoldInput;
use App\Modules\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Message\AMQPMessage;

uses(RefreshDatabase::class);

it('publishes to real RabbitMQ with publisher confirms and resends after a crash-after-publish lease expiry', function (): void {
    $host = (string) config('outbox.rabbitmq.host', 'rabbitmq');
    $port = (int) config('outbox.rabbitmq.port', 5672);
    $user = (string) config('outbox.rabbitmq.user', 'guest');
    $password = (string) config('outbox.rabbitmq.password', 'guest');
    $vhost = (string) config('outbox.rabbitmq.vhost', '/');

    $suffix = Str::lower(Str::random(8));
    $exchange = "test.api.events.{$suffix}";
    $queue = "test.api.consumer.{$suffix}";

    $conn = new AMQPStreamConnection($host, $port, $user, $password, $vhost);
    $channel = $conn->channel();
    $channel->exchange_declare($exchange, 'topic', false, true, false);
    $channel->queue_declare($queue, false, true, false, false);
    $channel->queue_bind($queue, $exchange, 'order.paid.v1');

    $publisher = new RabbitMqPublisher(
        host: $host,
        port: $port,
        user: $user,
        password: $password,
        vhost: $vhost,
        exchange: $exchange,
        confirmTimeoutSeconds: 5.0,
    );

    try {
        $tenant = Tenant::factory()->create();
        $now = CarbonImmutable::parse('2026-07-01 12:00:00', 'UTC');

        $event = Event::factory()->for($tenant)->create([
            'status' => EventStatus::Published,
            'currency' => 'USD',
            'starts_at' => CarbonImmutable::parse('2026-08-01 18:00:00', 'UTC'),
            'ends_at' => CarbonImmutable::parse('2026-08-01 22:00:00', 'UTC'),
        ]);

        $ticketType = TicketType::factory()->for($event)->create([
            'tenant_id' => $tenant->id,
            'capacity' => 5,
            'held_quantity' => 0,
            'sold_quantity' => 0,
            'base_price_minor' => 0,
        ]);

        app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
            tenantId: $tenant->id,
            eventId: $event->id,
            customerEmail: 'crash@example.com',
            lines: [new OrderLineInput($ticketType->id, 1)],
            now: $now,
        ));

        $relay = new RelayOutboxBatch($publisher);

        // Step 1: Claim and publish to RabbitMQ, then simulate a worker crash BEFORE marking the row published.
        $claimed = $relay->claimBatch(batchSize: 10, workerId: 'crashed-worker', leaseSeconds: 30, now: $now);
        expect($claimed)->toHaveCount(1);

        /** @var OutboxMessage $row */
        $row = $claimed->first();
        $publisher->publish($row);

        // Row is still pending because the worker crashed before updating status = published.
        expect($row->fresh()->status)->toBe(OutboxStatus::Pending);

        // Step 2: After lease expires, a healthy relay reclaims and resends the same message_id.
        $publishedCount = $relay->handle(batchSize: 10, leaseSeconds: 30, workerId: 'healthy-worker', now: $now->addSeconds(31));
        expect($publishedCount)->toBe(1)
            ->and($row->fresh()->status)->toBe(OutboxStatus::Published)
            ->and($row->fresh()->attempts)->toBe(2);

        // Both deliveries arrived on RabbitMQ with the identical message_id (at-least-once delivery).
        $first = $channel->basic_get($queue, true);
        $second = $channel->basic_get($queue, true);
        $third = $channel->basic_get($queue, true);

        expect($first)->toBeInstanceOf(AMQPMessage::class)
            ->and($second)->toBeInstanceOf(AMQPMessage::class)
            ->and($third)->toBeNull();

        /** @var array<string, mixed> $decoded1 */
        $decoded1 = json_decode($first->getBody(), true, 512, JSON_THROW_ON_ERROR);
        /** @var array<string, mixed> $decoded2 */
        $decoded2 = json_decode($second->getBody(), true, 512, JSON_THROW_ON_ERROR);

        expect($decoded1['message_id'])->toBe($row->message_id)
            ->and($decoded2['message_id'])->toBe($row->message_id)
            ->and($decoded1['event_type'])->toBe('order.paid')
            ->and($decoded1['schema_version'])->toBe(1);
    } finally {
        $publisher->disconnect();
        try {
            $channel->queue_delete($queue);
            $channel->exchange_delete($exchange);
        } catch (Throwable) {
        }
        $channel->close();
        $conn->close();
    }
});

it('keeps the outbox row pending when mandatory publish is returned as unroutable, then delivers once a queue is bound', function (): void {
    $host = (string) config('outbox.rabbitmq.host', 'rabbitmq');
    $port = (int) config('outbox.rabbitmq.port', 5672);
    $user = (string) config('outbox.rabbitmq.user', 'guest');
    $password = (string) config('outbox.rabbitmq.password', 'guest');
    $vhost = (string) config('outbox.rabbitmq.vhost', '/');

    $suffix = Str::lower(Str::random(8));
    $exchange = "test.api.unroutable.{$suffix}";
    $queue = "test.api.bound_later.{$suffix}";

    $conn = new AMQPStreamConnection($host, $port, $user, $password, $vhost);
    $channel = $conn->channel();
    // Exchange exists, but NO queue is bound yet.
    $channel->exchange_declare($exchange, 'topic', false, true, false);

    $publisher = new RabbitMqPublisher(
        host: $host,
        port: $port,
        user: $user,
        password: $password,
        vhost: $vhost,
        exchange: $exchange,
        confirmTimeoutSeconds: 5.0,
    );

    try {
        $tenant = Tenant::factory()->create();
        $now = CarbonImmutable::parse('2026-07-01 12:00:00', 'UTC');

        $event = Event::factory()->for($tenant)->create([
            'status' => EventStatus::Published,
            'currency' => 'USD',
            'starts_at' => CarbonImmutable::parse('2026-08-01 18:00:00', 'UTC'),
            'ends_at' => CarbonImmutable::parse('2026-08-01 22:00:00', 'UTC'),
        ]);

        $ticketType = TicketType::factory()->for($event)->create([
            'tenant_id' => $tenant->id,
            'capacity' => 5,
            'held_quantity' => 0,
            'sold_quantity' => 0,
            'base_price_minor' => 0,
        ]);

        app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
            tenantId: $tenant->id,
            eventId: $event->id,
            customerEmail: 'unroutable@example.com',
            lines: [new OrderLineInput($ticketType->id, 1)],
            now: $now,
        ));

        /** @var OutboxMessage $row */
        $row = OutboxMessage::query()->latest('id')->firstOrFail();

        $relay = new RelayOutboxBatch($publisher);
        $publishedFirst = $relay->handle(batchSize: 10, leaseSeconds: 30, workerId: 'worker-unroutable', now: $now);

        $row->refresh();
        expect($publishedFirst)->toBe(0)
            ->and($row->status)->toBe(OutboxStatus::Pending)
            ->and($row->last_error)->not->toBeNull();

        // Bind a queue later and retry after lease expiry.
        $channel->queue_declare($queue, false, true, false, false);
        $channel->queue_bind($queue, $exchange, 'order.paid.v1');

        $publishedSecond = $relay->handle(batchSize: 10, leaseSeconds: 30, workerId: 'worker-routable', now: $now->addSeconds(31));

        $row->refresh();
        expect($publishedSecond)->toBe(1)
            ->and($row->status)->toBe(OutboxStatus::Published)
            ->and($row->last_error)->toBeNull();

        $delivered = $channel->basic_get($queue, true);
        expect($delivered)->toBeInstanceOf(AMQPMessage::class);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($delivered->getBody(), true, 512, JSON_THROW_ON_ERROR);
        expect($decoded['message_id'])->toBe($row->message_id);
    } finally {
        $publisher->disconnect();
        try {
            $channel->queue_delete($queue);
            $channel->exchange_delete($exchange);
        } catch (Throwable) {
        }
        $channel->close();
        $conn->close();
    }
});
