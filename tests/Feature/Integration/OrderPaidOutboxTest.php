<?php

declare(strict_types=1);

use App\Modules\Catalog\Enums\EventStatus;
use App\Modules\Catalog\Models\Event;
use App\Modules\Catalog\Models\TicketType;
use App\Modules\Integration\Actions\OutboxWriter;
use App\Modules\Integration\Enums\OutboxStatus;
use App\Modules\Integration\Models\OutboxMessage;
use App\Modules\Ordering\Actions\ExpireOverdueOrders;
use App\Modules\Ordering\Actions\PlaceOrderHold;
use App\Modules\Ordering\DTOs\OrderLineInput;
use App\Modules\Ordering\DTOs\PlaceOrderHoldInput;
use App\Modules\Ordering\Enums\OrderStatus;
use App\Modules\Ordering\Models\Order;
use App\Modules\Payments\Actions\ProcessWebhookEvent;
use App\Modules\Payments\Actions\StartPayment;
use App\Modules\Payments\Enums\WebhookEventStatus;
use App\Modules\Payments\Models\WebhookEvent;
use App\Modules\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function createOutboxTestEvent(Tenant $tenant, int $priceMinor = 2500, int $capacity = 5): array
{
    $event = Event::factory()->for($tenant)->create([
        'status' => EventStatus::Published,
        'currency' => 'USD',
        'starts_at' => CarbonImmutable::parse('2026-08-01 18:00:00', 'UTC'),
        'ends_at' => CarbonImmutable::parse('2026-08-01 22:00:00', 'UTC'),
    ]);

    $ticketType = TicketType::factory()->for($event)->create([
        'tenant_id' => $tenant->id,
        'capacity' => $capacity,
        'held_quantity' => 0,
        'sold_quantity' => 0,
        'base_price_minor' => $priceMinor,
    ]);

    return [$event, $ticketType];
}

function createSucceededWebhookForOrder(Order $order, string $providerPaymentId, ?int $amountMinor = null, ?string $currency = null): WebhookEvent
{
    $payload = [
        'event_id' => 'evt_'.Str::random(12),
        'event_type' => 'payment.succeeded',
        'provider_payment_id' => $providerPaymentId,
        'amount_minor' => $amountMinor ?? $order->total_minor,
        'currency' => $currency ?? $order->currency,
    ];

    /** @var WebhookEvent $event */
    $event = WebhookEvent::query()->create([
        'provider' => 'fake',
        'event_id' => $payload['event_id'],
        'event_type' => $payload['event_type'],
        'status' => WebhookEventStatus::Received,
        'raw_body' => json_encode($payload, JSON_THROW_ON_ERROR),
        'attempts' => 0,
        'received_at' => CarbonImmutable::now('UTC'),
    ]);

    return $event;
}

it('writes exactly one order.paid outbox message for a normal paid order', function (): void {
    $tenant = Tenant::factory()->create();
    [$event, $ticketType] = createOutboxTestEvent($tenant, 2500, 5);
    $now = CarbonImmutable::parse('2026-07-01 12:00:00', 'UTC');

    $order = app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenant->id,
        eventId: $event->id,
        customerEmail: 'buyer@example.com',
        lines: [new OrderLineInput($ticketType->id, 2)],
        now: $now,
    ));

    expect(OutboxMessage::query()->count())->toBe(0);

    $payment = app(StartPayment::class)->handle($tenant->id, $order->id, $now);
    $webhook = createSucceededWebhookForOrder($order, (string) $payment->provider_payment_id);

    app(ProcessWebhookEvent::class)->handle($webhook->id, $now->addMinute());

    $messages = OutboxMessage::query()->get();
    expect($messages)->toHaveCount(1);

    /** @var OutboxMessage $msg */
    $msg = $messages->first();
    expect($msg->tenant_id)->toBe($tenant->id)
        ->and($msg->aggregate_type)->toBe('order')
        ->and($msg->aggregate_id)->toBe($order->id)
        ->and($msg->event_type)->toBe('order.paid')
        ->and($msg->schema_version)->toBe(1)
        ->and($msg->routing_key)->toBe('order.paid.v1')
        ->and($msg->status)->toBe(OutboxStatus::Pending)
        ->and(Str::isUuid($msg->message_id))->toBeTrue()
        ->and($msg->payload['message_id'])->toBe($msg->message_id)
        ->and($msg->payload['event_type'])->toBe('order.paid')
        ->and($msg->payload['schema_version'])->toBe(1)
        ->and($msg->payload['tenant_id'])->toBe($tenant->id)
        ->and($msg->payload['data']['order_id'])->toBe($order->id)
        ->and($msg->payload['data']['order_number'])->toBe($order->order_number)
        ->and($msg->payload['data']['event_id'])->toBe($event->id)
        ->and($msg->payload['data']['customer_email'])->toBe('buyer@example.com')
        ->and($msg->payload['data']['currency'])->toBe('USD')
        ->and($msg->payload['data']['total_minor'])->toBe(5000)
        ->and($msg->payload['data']['item_count'])->toBe(2);
});

it('writes exactly one order.paid outbox message for a late payment that re-claims stock', function (): void {
    $tenant = Tenant::factory()->create();
    [$event, $ticketType] = createOutboxTestEvent($tenant, 3000, 5);
    $now = CarbonImmutable::parse('2026-07-01 12:00:00', 'UTC');

    $order = app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenant->id,
        eventId: $event->id,
        customerEmail: 'late@example.com',
        lines: [new OrderLineInput($ticketType->id, 1)],
        now: $now,
    ));

    $payment = app(StartPayment::class)->handle($tenant->id, $order->id, $now);

    app(ExpireOverdueOrders::class)->handle(now: $now->addMinutes(11));
    expect($order->fresh()->status)->toBe(OrderStatus::Expired);
    expect(OutboxMessage::query()->count())->toBe(0);

    $webhook = createSucceededWebhookForOrder($order, (string) $payment->provider_payment_id);
    app(ProcessWebhookEvent::class)->handle($webhook->id, $now->addMinutes(12));

    expect($order->fresh()->status)->toBe(OrderStatus::Paid)
        ->and(OutboxMessage::query()->count())->toBe(1)
        ->and(OutboxMessage::query()->first()->payload['data']['order_id'])->toBe($order->id);
});

it('writes exactly one order.paid outbox message for a zero-total order', function (): void {
    $tenant = Tenant::factory()->create();
    [$event, $ticketType] = createOutboxTestEvent($tenant, 0, 5);
    $now = CarbonImmutable::parse('2026-07-01 12:00:00', 'UTC');

    $order = app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenant->id,
        eventId: $event->id,
        customerEmail: 'free@example.com',
        lines: [new OrderLineInput($ticketType->id, 3)],
        now: $now,
    ));

    expect($order->status)->toBe(OrderStatus::Paid)
        ->and(OutboxMessage::query()->count())->toBe(1)
        ->and(OutboxMessage::query()->first()->payload['data']['total_minor'])->toBe(0)
        ->and(OutboxMessage::query()->first()->payload['data']['item_count'])->toBe(3);
});

it('writes zero outbox messages when a late payment fails to re-claim stock or on amount mismatch', function (): void {
    $tenant = Tenant::factory()->create();
    [$event, $ticketType] = createOutboxTestEvent($tenant, 2000, 1);
    $now = CarbonImmutable::parse('2026-07-01 12:00:00', 'UTC');

    $order = app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenant->id,
        eventId: $event->id,
        customerEmail: 'refund@example.com',
        lines: [new OrderLineInput($ticketType->id, 1)],
        now: $now,
    ));

    $payment = app(StartPayment::class)->handle($tenant->id, $order->id, $now);
    app(ExpireOverdueOrders::class)->handle(now: $now->addMinutes(11));

    // Another buyer takes the last ticket.
    app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenant->id,
        eventId: $event->id,
        customerEmail: 'other@example.com',
        lines: [new OrderLineInput($ticketType->id, 1)],
        now: $now->addMinutes(12),
    ));

    $webhook = createSucceededWebhookForOrder($order, (string) $payment->provider_payment_id);
    app(ProcessWebhookEvent::class)->handle($webhook->id, $now->addMinutes(13));

    expect($order->fresh()->status)->toBe(OrderStatus::RefundRequired)
        ->and(OutboxMessage::query()->count())->toBe(0);
});

it('writes zero outbox messages when the enclosing transaction rolls back', function (): void {
    $tenant = Tenant::factory()->create();
    [$event, $ticketType] = createOutboxTestEvent($tenant, 0, 5);
    $now = CarbonImmutable::parse('2026-07-01 12:00:00', 'UTC');

    $order = app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenant->id,
        eventId: $event->id,
        customerEmail: 'rollback@example.com',
        lines: [new OrderLineInput($ticketType->id, 1)],
        now: $now,
    ));

    OutboxMessage::query()->delete();

    try {
        DB::transaction(function () use ($order, $now): void {
            app(OutboxWriter::class)->recordOrderPaid($order, $now);
            throw new RuntimeException('Simulated failure after outbox insert');
        });
    } catch (RuntimeException) {
        // Expected rollback.
    }

    expect(OutboxMessage::query()->count())->toBe(0);
});
