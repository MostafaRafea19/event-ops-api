<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Catalog\Enums\EventStatus;
use App\Modules\Catalog\Models\Event;
use App\Modules\Catalog\Models\TicketType;
use App\Modules\Ordering\Actions\PlaceOrderHold;
use App\Modules\Ordering\DTOs\OrderLineInput;
use App\Modules\Ordering\DTOs\PlaceOrderHoldInput;
use App\Modules\Tenancy\Actions\CreateAdminToken;
use App\Modules\Tenancy\Enums\TenantRole;
use App\Modules\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

it('rate limits repeated login attempts with 429 problem+json', function (): void {
    $email = 'throttle-'.uniqid().'@example.test';
    User::factory()->create([
        'email' => $email,
        'password' => Hash::make('correct-password'),
    ]);

    for ($i = 1; $i <= 10; $i++) {
        $this->postJson('/api/v1/auth/login', [
            'email' => $email,
            'password' => 'wrong-password',
        ])->assertStatus(401);
    }

    $this->postJson('/api/v1/auth/login', [
        'email' => $email,
        'password' => 'wrong-password',
    ])
        ->assertStatus(429)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('status', 429);
});

it('returns 409 problem+json when deleting an event or ticket type that has existing orders', function (): void {
    $tenant = Tenant::factory()->create();
    $owner = User::factory()->create();
    $tenant->users()->attach($owner->id, ['role' => TenantRole::Owner->value]);
    $token = app(CreateAdminToken::class)->handle($owner, 'test')->plainTextToken;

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
        'base_price_minor' => 2500,
    ]);

    app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenant->id,
        eventId: $event->id,
        customerEmail: 'buyer@example.com',
        lines: [new OrderLineInput($ticketType->id, 1)],
        now: CarbonImmutable::parse('2026-07-01 12:00:00', 'UTC'),
    ));

    $headers = [
        'Authorization' => "Bearer {$token}",
        'X-Tenant-Id' => (string) $tenant->id,
    ];

    $this->withHeaders($headers)
        ->deleteJson("/api/v1/admin/events/{$event->id}/ticket-types/{$ticketType->id}")
        ->assertStatus(409)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('status', 409);

    $this->withHeaders($headers)
        ->deleteJson("/api/v1/admin/events/{$event->id}")
        ->assertStatus(409)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('status', 409);
});

it('returns 422 problem+json on invalid date filters in admin order list', function (): void {
    $tenant = Tenant::factory()->create();
    $owner = User::factory()->create();
    $tenant->users()->attach($owner->id, ['role' => TenantRole::Owner->value]);
    $token = app(CreateAdminToken::class)->handle($owner, 'test')->plainTextToken;

    $this->withHeaders([
        'Authorization' => "Bearer {$token}",
        'X-Tenant-Id' => (string) $tenant->id,
    ])
        ->getJson('/api/v1/admin/orders?from=not-a-date')
        ->assertStatus(422)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonStructure(['errors' => ['from']]);
});
