<?php

declare(strict_types=1);

use App\Modules\Catalog\Models\Event;
use App\Modules\Catalog\Models\TicketType;
use App\Modules\Ordering\Actions\CancelOrder;
use App\Modules\Ordering\Actions\ExpireOverdueOrders;
use App\Modules\Ordering\Actions\PlaceOrderHold;
use App\Modules\Ordering\DTOs\OrderLineInput;
use App\Modules\Ordering\DTOs\PlaceOrderHoldInput;
use App\Modules\Ordering\Enums\OrderStatus;
use App\Modules\Ordering\Exceptions\InvalidOrderTransitionException;
use App\Modules\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;

it('expires overdue pending orders in batches and releases held stock exactly once', function (): void {
    $t0 = CarbonImmutable::parse('2027-04-01T12:00:00Z');
    $tenant = Tenant::factory()->create();
    $event = Event::factory()->for($tenant)->published()->create([
        'starts_at' => $t0->addDays(10),
        'ends_at' => $t0->addDays(10)->addHours(4),
    ]);
    $ticketType = TicketType::factory()->for($tenant)->for($event)->create([
        'capacity' => 20,
        'held_quantity' => 0,
        'sold_quantity' => 0,
    ]);

    $hold = app(PlaceOrderHold::class);

    // 3 orders placed at t0 (expire at t0 + 10m)
    $overdue1 = $hold->handle(new PlaceOrderHoldInput($tenant->id, $event->id, 'a@example.com', [new OrderLineInput($ticketType->id, 2)], now: $t0));
    $overdue2 = $hold->handle(new PlaceOrderHoldInput($tenant->id, $event->id, 'b@example.com', [new OrderLineInput($ticketType->id, 3)], now: $t0));
    $overdue3 = $hold->handle(new PlaceOrderHoldInput($tenant->id, $event->id, 'c@example.com', [new OrderLineInput($ticketType->id, 1)], now: $t0));

    // 1 order placed at t0 + 5m (expires at t0 + 15m -> NOT overdue at t0 + 10m)
    $stillActive = $hold->handle(new PlaceOrderHoldInput($tenant->id, $event->id, 'd@example.com', [new OrderLineInput($ticketType->id, 4)], now: $t0->addMinutes(5)));

    expect($ticketType->refresh()->held_quantity)->toBe(10);

    // Run expiry at t0 + 10m with batchSize=2 to exercise batching
    $expiredCount = app(ExpireOverdueOrders::class)->handle(now: $t0->addMinutes(10), batchSize: 2);

    expect($expiredCount)->toBe(3)
        ->and($overdue1->refresh()->status)->toBe(OrderStatus::Expired)
        ->and($overdue1->expired_at)->not->toBeNull()
        ->and($overdue2->refresh()->status)->toBe(OrderStatus::Expired)
        ->and($overdue3->refresh()->status)->toBe(OrderStatus::Expired)
        ->and($stillActive->refresh()->status)->toBe(OrderStatus::Pending)
        ->and($ticketType->refresh()->held_quantity)->toBe(4);

    // Running again is a no-op
    expect(app(ExpireOverdueOrders::class)->handle(now: $t0->addMinutes(10), batchSize: 2))->toBe(0)
        ->and($ticketType->refresh()->held_quantity)->toBe(4);
});

it('runs the orders:expire-holds artisan command', function (): void {
    $this->artisan('orders:expire-holds', ['--batch' => 50])
        ->expectsOutput('Expired 0 overdue order(s).')
        ->assertSuccessful();
});

it('cancels a pending order, releases held stock, and rejects non-pending transitions', function (): void {
    $t0 = CarbonImmutable::parse('2027-04-01T12:00:00Z');
    $tenant = Tenant::factory()->create();
    $event = Event::factory()->for($tenant)->published()->create([
        'starts_at' => $t0->addDays(10),
        'ends_at' => $t0->addDays(10)->addHours(4),
    ]);
    $ticketType = TicketType::factory()->for($tenant)->for($event)->create([
        'capacity' => 10,
        'held_quantity' => 0,
        'sold_quantity' => 0,
    ]);

    $order = app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenant->id,
        eventId: $event->id,
        customerEmail: 'buyer@example.com',
        lines: [new OrderLineInput($ticketType->id, 3)],
        now: $t0,
    ));

    expect($ticketType->refresh()->held_quantity)->toBe(3);

    $cancelled = app(CancelOrder::class)->handle($tenant->id, $order->id, $t0->addMinute());

    expect($cancelled->status)->toBe(OrderStatus::Cancelled)
        ->and($cancelled->cancelled_at?->utc()->toIso8601String())->toBe($t0->addMinute()->toIso8601String())
        ->and($ticketType->refresh()->held_quantity)->toBe(0);

    // Cancelling again throws InvalidOrderTransitionException
    expect(fn () => app(CancelOrder::class)->handle($tenant->id, $order->id))
        ->toThrow(InvalidOrderTransitionException::class);
});
