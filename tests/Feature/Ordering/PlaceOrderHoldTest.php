<?php

declare(strict_types=1);

use App\Modules\Catalog\Enums\EventStatus;
use App\Modules\Catalog\Models\Event;
use App\Modules\Catalog\Models\PriceRule;
use App\Modules\Catalog\Models\TicketType;
use App\Modules\Ordering\Actions\PlaceOrderHold;
use App\Modules\Ordering\DTOs\OrderLineInput;
use App\Modules\Ordering\DTOs\PlaceOrderHoldInput;
use App\Modules\Ordering\Enums\OrderStatus;
use App\Modules\Ordering\Exceptions\EventNotAvailableException;
use App\Modules\Ordering\Exceptions\InsufficientStockException;
use App\Modules\Ordering\Exceptions\InvalidOrderLineException;
use App\Modules\Ordering\Exceptions\InvalidPromoCodeException;
use App\Modules\Ordering\Exceptions\TicketSalesClosedException;
use App\Modules\Ordering\Models\Order;
use App\Modules\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;

it('creates a pending order expiring in 10 minutes, raises held_quantity, and snapshots prices', function (): void {
    $now = CarbonImmutable::parse('2027-04-01T12:00:00Z');
    $tenant = Tenant::factory()->create(['default_currency' => 'USD']);
    $event = Event::factory()->for($tenant)->published()->create([
        'currency' => 'USD',
        'starts_at' => $now->addDays(10),
        'ends_at' => $now->addDays(10)->addHours(4),
    ]);

    $ga = TicketType::factory()->for($tenant)->for($event)->create([
        'name' => 'General Admission',
        'base_price_minor' => 5000,
        'capacity' => 50,
        'held_quantity' => 2,
        'sold_quantity' => 5,
    ]);

    $vip = TicketType::factory()->for($tenant)->for($event)->create([
        'name' => 'VIP Pass',
        'base_price_minor' => 10000,
        'capacity' => 20,
        'held_quantity' => 0,
        'sold_quantity' => 1,
    ]);

    // Early bird on GA: 4000 minor units
    PriceRule::factory()->earlyBird($ga, 4000)->create([
        'starts_at' => $now->subHour(),
        'ends_at' => $now->addHour(),
        'is_active' => true,
    ]);

    // Event-wide 10% promo
    PriceRule::factory()->for($tenant)->for($event)->create([
        'code' => 'SPRING10',
        'discount_percent' => 10,
        'is_active' => true,
    ]);

    $order = app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenant->id,
        eventId: $event->id,
        customerEmail: 'buyer@example.com',
        lines: [
            new OrderLineInput($ga->id, 2),
            new OrderLineInput($vip->id, 1),
        ],
        promoCode: 'spring10',
        now: $now,
    ));

    // GA: 2 * 4000 = 8000 subtotal, 10% = 800 discount, 7200 total
    // VIP: 1 * 10000 = 10000 subtotal, 10% = 1000 discount, 9000 total
    // Order: 18000 subtotal, 1800 discount, 16200 total
    expect($order->status)->toBe(OrderStatus::Pending)
        ->and($order->currency)->toBe('USD')
        ->and($order->promo_code)->toBe('SPRING10')
        ->and($order->subtotal_minor)->toBe(18000)
        ->and($order->discount_minor)->toBe(1800)
        ->and($order->total_minor)->toBe(16200)
        ->and($order->paid_at)->toBeNull()
        ->and($order->expires_at?->utc()->toIso8601String())->toBe($now->addMinutes(10)->toIso8601String());

    expect($ga->refresh()->held_quantity)->toBe(4)
        ->and($ga->sold_quantity)->toBe(5)
        ->and($vip->refresh()->held_quantity)->toBe(1)
        ->and($vip->sold_quantity)->toBe(1);

    $items = $order->items()->orderBy('ticket_type_id')->get();
    expect($items)->toHaveCount(2)
        ->and($items[0]->ticket_type_name)->toBe('General Admission')
        ->and($items[0]->currency)->toBe('USD')
        ->and($items[0]->base_unit_price_minor)->toBe(5000)
        ->and($items[0]->effective_unit_price_minor)->toBe(4000)
        ->and($items[0]->line_subtotal_minor)->toBe(8000)
        ->and($items[0]->line_discount_minor)->toBe(800)
        ->and($items[0]->line_total_minor)->toBe(7200)
        ->and($items[0]->pricing_snapshot)->toBeArray()->not->toBeEmpty();
});

it('leaves stock and orders completely unchanged if any line lacks sufficient stock', function (): void {
    $tenant = Tenant::factory()->create();
    $event = Event::factory()->for($tenant)->published()->create();

    $available = TicketType::factory()->for($tenant)->for($event)->create([
        'capacity' => 10,
        'held_quantity' => 2,
        'sold_quantity' => 0,
    ]);

    $almostSoldOut = TicketType::factory()->for($tenant)->for($event)->create([
        'capacity' => 5,
        'held_quantity' => 3,
        'sold_quantity' => 1, // only 1 left
    ]);

    expect(fn (): Order => app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenant->id,
        eventId: $event->id,
        customerEmail: 'buyer@example.com',
        lines: [
            new OrderLineInput($available->id, 2),
            new OrderLineInput($almostSoldOut->id, 2),
        ],
    )))->toThrow(InsufficientStockException::class);

    expect($available->refresh()->held_quantity)->toBe(2)
        ->and($almostSoldOut->refresh()->held_quantity)->toBe(3)
        ->and(Order::query()->count())->toBe(0);
});

it('rejects unpublished events', function (EventStatus $status): void {
    $tenant = Tenant::factory()->create();
    $event = Event::factory()->for($tenant)->create(['status' => $status]);
    $ticketType = TicketType::factory()->for($tenant)->for($event)->create(['capacity' => 10]);

    expect(fn (): Order => app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenant->id,
        eventId: $event->id,
        customerEmail: 'buyer@example.com',
        lines: [new OrderLineInput($ticketType->id, 1)],
    )))->toThrow(EventNotAvailableException::class);

    expect($ticketType->refresh()->held_quantity)->toBe(0)
        ->and(Order::query()->count())->toBe(0);
})->with([
    'draft' => [EventStatus::Draft],
    'cancelled' => [EventStatus::Cancelled],
]);

it('rejects orders once the event has ended at the exact ends_at boundary', function (): void {
    $endsAt = CarbonImmutable::parse('2027-06-01T20:00:00Z');
    $tenant = Tenant::factory()->create();
    $event = Event::factory()->for($tenant)->published()->create([
        'starts_at' => $endsAt->subHours(4),
        'ends_at' => $endsAt,
    ]);
    $ticketType = TicketType::factory()->for($tenant)->for($event)->create(['capacity' => 10]);

    // At exact ends_at -> rejected
    expect(fn (): Order => app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenant->id,
        eventId: $event->id,
        customerEmail: 'late@example.com',
        lines: [new OrderLineInput($ticketType->id, 1)],
        now: $endsAt,
    )))->toThrow(EventNotAvailableException::class);

    expect($ticketType->refresh()->held_quantity)->toBe(0)
        ->and(Order::query()->count())->toBe(0);

    // 1 second before ends_at -> succeeds
    $order = app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenant->id,
        eventId: $event->id,
        customerEmail: 'ontime@example.com',
        lines: [new OrderLineInput($ticketType->id, 1)],
        now: $endsAt->subSecond(),
    ));

    expect($order->status)->toBe(OrderStatus::Pending)
        ->and($ticketType->refresh()->held_quantity)->toBe(1);
});

it('rejects ticket types whose sales window is closed', function (string $atIso): void {
    $tenant = Tenant::factory()->create();
    $event = Event::factory()->for($tenant)->published()->create([
        'starts_at' => CarbonImmutable::parse('2027-05-10T10:00:00Z'),
        'ends_at' => CarbonImmutable::parse('2027-05-10T14:00:00Z'),
    ]);
    $ticketType = TicketType::factory()->for($tenant)->for($event)->create([
        'capacity' => 10,
        'sales_starts_at' => CarbonImmutable::parse('2027-05-01T10:00:00Z'),
        'sales_ends_at' => CarbonImmutable::parse('2027-05-02T10:00:00Z'),
    ]);

    expect(fn (): Order => app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenant->id,
        eventId: $event->id,
        customerEmail: 'buyer@example.com',
        lines: [new OrderLineInput($ticketType->id, 1)],
        now: CarbonImmutable::parse($atIso),
    )))->toThrow(TicketSalesClosedException::class);

    expect($ticketType->refresh()->held_quantity)->toBe(0);
})->with([
    'before sales_starts_at' => ['2027-05-01T09:59:59Z'],
    'at exact sales_ends_at (half-open)' => ['2027-05-02T10:00:00Z'],
    'after sales_ends_at' => ['2027-05-02T10:00:01Z'],
]);

it('rejects ticket types from another event or another tenant', function (): void {
    $tenantA = Tenant::factory()->create();
    $tenantB = Tenant::factory()->create();

    $eventA1 = Event::factory()->for($tenantA)->published()->create();
    $eventA2 = Event::factory()->for($tenantA)->published()->create();
    $ticketTypeA2 = TicketType::factory()->for($tenantA)->for($eventA2)->create();

    $eventB = Event::factory()->for($tenantB)->published()->create();
    $ticketTypeB = TicketType::factory()->for($tenantB)->for($eventB)->create();

    expect(fn (): Order => app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenantA->id,
        eventId: $eventA1->id,
        customerEmail: 'buyer@example.com',
        lines: [new OrderLineInput($ticketTypeA2->id, 1)],
    )))->toThrow(InvalidOrderLineException::class);

    expect(fn (): Order => app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenantA->id,
        eventId: $eventA1->id,
        customerEmail: 'buyer@example.com',
        lines: [new OrderLineInput($ticketTypeB->id, 1)],
    )))->toThrow(InvalidOrderLineException::class);

    expect($ticketTypeA2->refresh()->held_quantity)->toBe(0)
        ->and($ticketTypeA2->sold_quantity)->toBe(0)
        ->and($ticketTypeB->refresh()->held_quantity)->toBe(0)
        ->and($ticketTypeB->sold_quantity)->toBe(0)
        ->and(Order::query()->count())->toBe(0);
});

it('rejects empty lines, duplicate ticket type lines, and zero or negative quantities without modifying stock or orders', function (): void {
    $tenant = Tenant::factory()->create();
    $event = Event::factory()->for($tenant)->published()->create();
    $ticketType = TicketType::factory()->for($tenant)->for($event)->create(['capacity' => 10]);

    // Empty lines
    expect(fn (): Order => app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenant->id,
        eventId: $event->id,
        customerEmail: 'buyer@example.com',
        lines: [],
    )))->toThrow(InvalidOrderLineException::class);

    // Duplicate ticket type
    expect(fn (): Order => app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenant->id,
        eventId: $event->id,
        customerEmail: 'buyer@example.com',
        lines: [
            new OrderLineInput($ticketType->id, 1),
            new OrderLineInput($ticketType->id, 2),
        ],
    )))->toThrow(InvalidOrderLineException::class);

    // Zero quantity
    expect(fn (): Order => app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenant->id,
        eventId: $event->id,
        customerEmail: 'buyer@example.com',
        lines: [new OrderLineInput($ticketType->id, 0)],
    )))->toThrow(InvalidOrderLineException::class);

    // Negative quantity
    expect(fn (): Order => app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenant->id,
        eventId: $event->id,
        customerEmail: 'buyer@example.com',
        lines: [new OrderLineInput($ticketType->id, -2)],
    )))->toThrow(InvalidOrderLineException::class);

    expect($ticketType->refresh()->held_quantity)->toBe(0)
        ->and($ticketType->sold_quantity)->toBe(0)
        ->and(Order::query()->count())->toBe(0);
});

it('throws ModelNotFoundException when the event belongs to another tenant', function (): void {
    $tenantA = Tenant::factory()->create();
    $tenantB = Tenant::factory()->create();

    $eventB = Event::factory()->for($tenantB)->published()->create();
    $ticketTypeB = TicketType::factory()->for($tenantB)->for($eventB)->create(['capacity' => 10]);

    expect(fn (): Order => app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenantA->id,
        eventId: $eventB->id,
        customerEmail: 'buyer@example.com',
        lines: [new OrderLineInput($ticketTypeB->id, 1)],
    )))->toThrow(ModelNotFoundException::class);

    expect($ticketTypeB->refresh()->held_quantity)->toBe(0)
        ->and($ticketTypeB->sold_quantity)->toBe(0)
        ->and(Order::query()->count())->toBe(0);
});

it('rejects unknown, inactive, or expired promo codes without modifying stock or orders', function (
    string $promoCode,
): void {
    $now = CarbonImmutable::parse('2027-04-01T12:00:00Z');
    $tenant = Tenant::factory()->create();
    $event = Event::factory()->for($tenant)->published()->create([
        'starts_at' => $now->addDays(10),
        'ends_at' => $now->addDays(10)->addHours(4),
    ]);
    $ticketType = TicketType::factory()->for($tenant)->for($event)->create(['capacity' => 10]);

    PriceRule::factory()->for($tenant)->for($event)->create([
        'code' => 'INACTIVE10',
        'discount_percent' => 10,
        'is_active' => false,
    ]);

    PriceRule::factory()->for($tenant)->for($event)->create([
        'code' => 'EXPIRED10',
        'discount_percent' => 10,
        'starts_at' => $now->subDays(2),
        'ends_at' => $now, // half-open: expired at exact ends_at
        'is_active' => true,
    ]);

    expect(fn (): Order => app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenant->id,
        eventId: $event->id,
        customerEmail: 'buyer@example.com',
        lines: [new OrderLineInput($ticketType->id, 1)],
        promoCode: $promoCode,
        now: $now,
    )))->toThrow(InvalidPromoCodeException::class);

    expect($ticketType->refresh()->held_quantity)->toBe(0)
        ->and($ticketType->sold_quantity)->toBe(0)
        ->and(Order::query()->count())->toBe(0);
})->with([
    'unknown promo code' => ['DOESNOTEXIST'],
    'inactive promo code' => ['INACTIVE10'],
    'expired promo code' => ['EXPIRED10'],
]);

it('succeeds when holding exactly the remaining stock', function (): void {
    $tenant = Tenant::factory()->create();
    $event = Event::factory()->for($tenant)->published()->create();
    $ticketType = TicketType::factory()->for($tenant)->for($event)->create([
        'capacity' => 10,
        'held_quantity' => 4,
        'sold_quantity' => 3, // 3 remaining
    ]);

    $order = app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenant->id,
        eventId: $event->id,
        customerEmail: 'buyer@example.com',
        lines: [new OrderLineInput($ticketType->id, 3)],
    ));

    expect($order->status)->toBe(OrderStatus::Pending)
        ->and($ticketType->refresh()->held_quantity)->toBe(7)
        ->and($ticketType->availableQuantity())->toBe(0);
});

it('marks a zero-total order as paid immediately and counts stock as sold rather than held', function (): void {
    $now = CarbonImmutable::parse('2027-04-01T12:00:00Z');
    $tenant = Tenant::factory()->create();
    $event = Event::factory()->for($tenant)->published()->create([
        'starts_at' => $now->addDays(10),
        'ends_at' => $now->addDays(10)->addHours(4),
    ]);
    $ticketType = TicketType::factory()->for($tenant)->for($event)->create([
        'base_price_minor' => 5000,
        'capacity' => 10,
        'held_quantity' => 1,
        'sold_quantity' => 2,
    ]);

    PriceRule::factory()->for($tenant)->for($event)->create([
        'code' => 'FREE100',
        'discount_percent' => 100,
        'is_active' => true,
    ]);

    $order = app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenant->id,
        eventId: $event->id,
        customerEmail: 'comp@example.com',
        lines: [new OrderLineInput($ticketType->id, 2)],
        promoCode: 'FREE100',
        now: $now,
    ));

    expect($order->status)->toBe(OrderStatus::Paid)
        ->and($order->total_minor)->toBe(0)
        ->and($order->paid_at?->utc()->toIso8601String())->toBe($now->toIso8601String())
        ->and($order->expires_at)->toBeNull()
        ->and($ticketType->refresh()->held_quantity)->toBe(1)
        ->and($ticketType->sold_quantity)->toBe(4);
});
