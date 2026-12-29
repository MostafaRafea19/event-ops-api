<?php

declare(strict_types=1);

use App\Modules\Catalog\Enums\EventStatus;
use App\Modules\Catalog\Models\Event;
use App\Modules\Catalog\Models\TicketType;
use App\Modules\Integration\Actions\RelayOutboxBatch;
use App\Modules\Integration\Contracts\MessagePublisher;
use App\Modules\Integration\Enums\OutboxStatus;
use App\Modules\Integration\Exceptions\BrokerConnectionException;
use App\Modules\Integration\Models\OutboxMessage;
use App\Modules\Ordering\Actions\PlaceOrderHold;
use App\Modules\Ordering\DTOs\OrderLineInput;
use App\Modules\Ordering\DTOs\PlaceOrderHoldInput;
use App\Modules\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function createPendingOutboxMessage(Tenant $tenant, CarbonImmutable $now): OutboxMessage
{
    $event = Event::factory()->for($tenant)->create([
        'status' => EventStatus::Published,
        'currency' => 'USD',
        'starts_at' => CarbonImmutable::parse('2026-08-01 18:00:00', 'UTC'),
        'ends_at' => CarbonImmutable::parse('2026-08-01 22:00:00', 'UTC'),
    ]);

    $ticketType = TicketType::factory()->for($event)->create([
        'tenant_id' => $tenant->id,
        'capacity' => 10,
        'held_quantity' => 0,
        'sold_quantity' => 0,
        'base_price_minor' => 0,
    ]);

    app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenant->id,
        eventId: $event->id,
        customerEmail: 'relay@example.com',
        lines: [new OrderLineInput($ticketType->id, 1)],
        now: $now,
    ));

    /** @var OutboxMessage $message */
    $message = OutboxMessage::query()->latest('id')->firstOrFail();

    return $message;
}

it('publishes outside any database transaction and marks the row published', function (): void {
    $tenant = Tenant::factory()->create();
    $now = CarbonImmutable::parse('2026-07-01 12:00:00', 'UTC');
    $message = createPendingOutboxMessage($tenant, $now);

    // RefreshDatabase wraps tests in a transaction (level 1); verify relay does NOT add a nested transaction.
    $baselineTxLevel = DB::transactionLevel();
    $seenTxLevel = null;
    $publishedIds = [];

    $publisher = new class($publishedIds, $seenTxLevel) implements MessagePublisher
    {
        /** @param list<string> $publishedIds */
        public function __construct(
            private array &$publishedIds,
            private ?int &$seenTxLevel,
        ) {}

        public function publish(OutboxMessage $message): void
        {
            $this->seenTxLevel = DB::transactionLevel();
            $this->publishedIds[] = $message->message_id;
        }
    };

    $relay = new RelayOutboxBatch($publisher);
    $count = $relay->handle(batchSize: 10, leaseSeconds: 30, workerId: 'worker-1', now: $now);

    $message->refresh();

    expect($count)->toBe(1)
        ->and($seenTxLevel)->toBe($baselineTxLevel)
        ->and($publishedIds)->toBe([$message->message_id])
        ->and($message->status)->toBe(OutboxStatus::Published)
        ->and($message->published_at)->not->toBeNull()
        ->and($message->leased_by)->toBeNull()
        ->and($message->leased_until)->toBeNull()
        ->and($message->attempts)->toBe(1);
});

it('keeps rows under an active lease skipped and retries them once the lease expires', function (): void {
    $tenant = Tenant::factory()->create();
    $now = CarbonImmutable::parse('2026-07-01 12:00:00', 'UTC');
    $message = createPendingOutboxMessage($tenant, $now);

    $failingPublisher = new class implements MessagePublisher
    {
        public function publish(OutboxMessage $message): void
        {
            throw new RuntimeException('Broker temporarily unreachable');
        }
    };

    $relay1 = new RelayOutboxBatch($failingPublisher);
    expect($relay1->handle(batchSize: 10, leaseSeconds: 30, workerId: 'worker-1', now: $now))->toBe(0);

    $message->refresh();
    expect($message->status)->toBe(OutboxStatus::Pending)
        ->and($message->leased_by)->toBe('worker-1')
        ->and($message->attempts)->toBe(1)
        ->and($message->last_error)->toContain('Broker temporarily unreachable');

    // While the lease is still active (10s later), another worker skips it.
    $publishedIds = [];
    $succeedingPublisher = new class($publishedIds) implements MessagePublisher
    {
        /** @param list<string> $publishedIds */
        public function __construct(private array &$publishedIds) {}

        public function publish(OutboxMessage $message): void
        {
            $this->publishedIds[] = $message->message_id;
        }
    };

    $relay2 = new RelayOutboxBatch($succeedingPublisher);
    expect($relay2->handle(batchSize: 10, leaseSeconds: 30, workerId: 'worker-2', now: $now->addSeconds(10)))->toBe(0)
        ->and($publishedIds)->toBe([]);

    // Once the lease has expired (31s later), worker-2 claims and publishes it.
    expect($relay2->handle(batchSize: 10, leaseSeconds: 30, workerId: 'worker-2', now: $now->addSeconds(31)))->toBe(1)
        ->and($publishedIds)->toBe([$message->message_id]);

    $message->refresh();
    expect($message->status)->toBe(OutboxStatus::Published)
        ->and($message->attempts)->toBe(2)
        ->and($message->last_error)->toBeNull();
});

it('stops the batch on broker connection failure and releases unpublished rows immediately', function (): void {
    $tenant = Tenant::factory()->create();
    $now = CarbonImmutable::parse('2026-07-01 12:00:00', 'UTC');
    $msg1 = createPendingOutboxMessage($tenant, $now);
    $msg2 = createPendingOutboxMessage($tenant, $now);
    $msg3 = createPendingOutboxMessage($tenant, $now);

    $attempted = [];
    $publisher = new class($attempted) implements MessagePublisher
    {
        /** @param list<int> $attempted */
        public function __construct(private array &$attempted) {}

        public function publish(OutboxMessage $message): void
        {
            $this->attempted[] = $message->id;
            throw new BrokerConnectionException('RabbitMQ socket closed');
        }
    };

    $relay = new RelayOutboxBatch($publisher);
    $published = $relay->handle(batchSize: 10, leaseSeconds: 30, workerId: 'worker-conn', now: $now);

    $msg1->refresh();
    $msg2->refresh();
    $msg3->refresh();

    expect($published)->toBe(0)
        ->and($attempted)->toBe([$msg1->id])
        ->and($msg1->status)->toBe(OutboxStatus::Pending)
        ->and($msg1->last_error)->toContain('RabbitMQ socket closed')
        ->and($msg2->status)->toBe(OutboxStatus::Pending)
        ->and($msg2->leased_by)->toBeNull()
        ->and($msg2->leased_until)->toBeNull()
        ->and($msg3->status)->toBe(OutboxStatus::Pending)
        ->and($msg3->leased_by)->toBeNull()
        ->and($msg3->leased_until)->toBeNull();
});

it('stops the batch when the lease is close to expiring and releases unpublished rows', function (): void {
    $tenant = Tenant::factory()->create();
    $now = CarbonImmutable::parse('2026-07-01 12:00:00', 'UTC');
    $msg1 = createPendingOutboxMessage($tenant, $now);
    $msg2 = createPendingOutboxMessage($tenant, $now);
    $msg3 = createPendingOutboxMessage($tenant, $now);

    $currentTime = $now;
    $publishedIds = [];

    $publisher = new class($publishedIds, $currentTime) implements MessagePublisher
    {
        /** @param list<int> $publishedIds */
        public function __construct(
            private array &$publishedIds,
            private CarbonImmutable &$currentTime,
        ) {}

        public function publish(OutboxMessage $message): void
        {
            $this->publishedIds[] = $message->id;
            // Simulate a slow publish that leaves only 2 seconds on a 10-second lease.
            $this->currentTime = $this->currentTime->addSeconds(8);
        }
    };

    $clock = static function () use (&$currentTime): CarbonImmutable {
        return $currentTime;
    };

    $relay = new RelayOutboxBatch($publisher);
    $published = $relay->handle(
        batchSize: 10,
        leaseSeconds: 10,
        workerId: 'worker-slow',
        now: $now,
        leaseSafetyMarginSeconds: 3,
        clock: $clock,
    );

    $msg1->refresh();
    $msg2->refresh();
    $msg3->refresh();

    expect($published)->toBe(1)
        ->and($publishedIds)->toBe([$msg1->id])
        ->and($msg1->status)->toBe(OutboxStatus::Published)
        ->and($msg2->status)->toBe(OutboxStatus::Pending)
        ->and($msg2->leased_by)->toBeNull()
        ->and($msg2->leased_until)->toBeNull()
        ->and($msg3->status)->toBe(OutboxStatus::Pending)
        ->and($msg3->leased_by)->toBeNull()
        ->and($msg3->leased_until)->toBeNull();
});
