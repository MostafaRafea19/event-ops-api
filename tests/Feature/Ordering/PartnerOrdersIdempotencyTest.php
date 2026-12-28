<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Catalog\Models\Event;
use App\Modules\Catalog\Models\TicketType;
use App\Modules\Ordering\Models\IdempotencyKey;
use App\Modules\Ordering\Models\Order;
use App\Modules\Tenancy\Actions\CreatePartnerToken;
use App\Modules\Tenancy\Enums\TenantRole;
use App\Modules\Tenancy\Models\Tenant;

it('requires an Idempotency-Key header on POST /partner/orders', function (): void {
    $tenant = Tenant::factory()->create();
    $owner = User::factory()->create();
    $tenant->users()->attach($owner->id, ['role' => TenantRole::Owner->value]);
    $event = Event::factory()->for($tenant)->published()->create();
    $ticketType = TicketType::factory()->for($tenant)->for($event)->create(['capacity' => 10]);

    $token = (new CreatePartnerToken)->handle($owner, $tenant, 'partner', ['orders:write', 'orders:read'])->plainTextToken;

    $this->withToken($token)
        ->postJson('/api/v1/partner/orders', [
            'event_id' => $event->id,
            'customer_email' => 'buyer@example.com',
            'lines' => [['ticket_type_id' => $ticketType->id, 'quantity' => 1]],
        ])
        ->assertBadRequest()
        ->assertHeader('Content-Type', 'application/problem+json');
});

it('replays stored response for same key and body, rejects different body with 409, and scopes keys per token', function (): void {
    $tenant = Tenant::factory()->create();
    $owner = User::factory()->create();
    $tenant->users()->attach($owner->id, ['role' => TenantRole::Owner->value]);
    $event = Event::factory()->for($tenant)->published()->create();
    $ticketType = TicketType::factory()->for($tenant)->for($event)->create(['capacity' => 10]);

    $partnerAction = new CreatePartnerToken;
    $tokenA = $partnerAction->handle($owner, $tenant, 'partner-a', ['orders:write', 'orders:read'])->plainTextToken;
    $tokenB = $partnerAction->handle($owner, $tenant, 'partner-b', ['orders:write', 'orders:read'])->plainTextToken;

    $payload = [
        'event_id' => $event->id,
        'customer_email' => 'buyer@example.com',
        'lines' => [['ticket_type_id' => $ticketType->id, 'quantity' => 2]],
    ];

    $first = $this->withToken($tokenA)
        ->withHeader('Idempotency-Key', 'order-key-1')
        ->postJson('/api/v1/partner/orders', $payload);

    $first->assertCreated()
        ->assertHeader('Idempotency-Replayed', 'false');

    // Same token, same key, same body -> exact replay
    $replay = $this->withToken($tokenA)
        ->withHeader('Idempotency-Key', 'order-key-1')
        ->postJson('/api/v1/partner/orders', $payload);

    $replay->assertCreated()
        ->assertHeader('Idempotency-Replayed', 'true');

    expect($replay->json())->toEqual($first->json())
        ->and($ticketType->refresh()->held_quantity)->toBe(2)
        ->and(Order::query()->count())->toBe(1);

    // Same token, same key, different body -> 409 problem+json
    $this->withToken($tokenA)
        ->withHeader('Idempotency-Key', 'order-key-1')
        ->postJson('/api/v1/partner/orders', [
            ...$payload,
            'lines' => [['ticket_type_id' => $ticketType->id, 'quantity' => 3]],
        ])
        ->assertConflict()
        ->assertHeader('Content-Type', 'application/problem+json');

    // Different token, same key -> creates a distinct order
    auth()->forgetGuards();
    $secondClient = $this->withToken($tokenB)
        ->withHeader('Idempotency-Key', 'order-key-1')
        ->postJson('/api/v1/partner/orders', $payload);

    $secondClient->assertCreated()
        ->assertHeader('Idempotency-Replayed', 'false');

    expect($secondClient->json('data.id'))->not->toBe($first->json('data.id'))
        ->and($ticketType->refresh()->held_quantity)->toBe(4)
        ->and(Order::query()->count())->toBe(2);
});

it('leaves no idempotency key behind when an order fails and returns proper problem+json status codes', function (): void {
    $tenantA = Tenant::factory()->create();
    $tenantB = Tenant::factory()->create();
    $ownerA = User::factory()->create();
    $tenantA->users()->attach($ownerA->id, ['role' => TenantRole::Owner->value]);

    $eventA = Event::factory()->for($tenantA)->published()->create();
    $ticketTypeA = TicketType::factory()->for($tenantA)->for($eventA)->create(['capacity' => 1]);

    $eventB = Event::factory()->for($tenantB)->published()->create();
    $ticketTypeB = TicketType::factory()->for($tenantB)->for($eventB)->create(['capacity' => 5]);
    $orderB = Order::factory()->for($tenantB)->for($eventB)->create();

    $tokenA = (new CreatePartnerToken)->handle($ownerA, $tenantA, 'partner-a', ['orders:write', 'orders:read'])->plainTextToken;

    // Insufficient stock -> 409 and NO idempotency key persisted
    $this->withToken($tokenA)
        ->withHeader('Idempotency-Key', 'retryable-key')
        ->postJson('/api/v1/partner/orders', [
            'event_id' => $eventA->id,
            'customer_email' => 'buyer@example.com',
            'lines' => [['ticket_type_id' => $ticketTypeA->id, 'quantity' => 2]],
        ])
        ->assertConflict()
        ->assertHeader('Content-Type', 'application/problem+json');

    expect(IdempotencyKey::query()->count())->toBe(0);

    // Same key can now succeed once capacity is available
    $ticketTypeA->update(['capacity' => 5]);

    $created = $this->withToken($tokenA)
        ->withHeader('Idempotency-Key', 'retryable-key')
        ->postJson('/api/v1/partner/orders', [
            'event_id' => $eventA->id,
            'customer_email' => 'buyer@example.com',
            'lines' => [['ticket_type_id' => $ticketTypeA->id, 'quantity' => 2]],
        ])
        ->assertCreated();

    $orderId = (int) $created->json('data.id');

    // Partner read own order -> 200
    $this->withToken($tokenA)
        ->getJson("/api/v1/partner/orders/{$orderId}")
        ->assertOk()
        ->assertJsonPath('data.id', $orderId);

    // Cross-tenant event on create -> 404
    $this->withToken($tokenA)
        ->withHeader('Idempotency-Key', 'cross-tenant-key')
        ->postJson('/api/v1/partner/orders', [
            'event_id' => $eventB->id,
            'customer_email' => 'buyer@example.com',
            'lines' => [['ticket_type_id' => $ticketTypeB->id, 'quantity' => 1]],
        ])
        ->assertNotFound()
        ->assertHeader('Content-Type', 'application/problem+json');

    // Cross-tenant order on read -> 404
    $this->withToken($tokenA)
        ->getJson("/api/v1/partner/orders/{$orderB->id}")
        ->assertNotFound()
        ->assertHeader('Content-Type', 'application/problem+json');

    // Invalid promo code -> 422
    $this->withToken($tokenA)
        ->withHeader('Idempotency-Key', 'bad-promo-key')
        ->postJson('/api/v1/partner/orders', [
            'event_id' => $eventA->id,
            'customer_email' => 'buyer@example.com',
            'promo_code' => 'NOPE',
            'lines' => [['ticket_type_id' => $ticketTypeA->id, 'quantity' => 1]],
        ])
        ->assertUnprocessable()
        ->assertHeader('Content-Type', 'application/problem+json');
});
