<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Catalog\Models\Event;
use App\Modules\Catalog\Models\TicketType;
use App\Modules\Tenancy\Actions\CreateAdminToken;
use App\Modules\Tenancy\Enums\TenantRole;
use App\Modules\Tenancy\Models\Tenant;

it('manages ticket types and prevents lowering capacity below held plus sold', function (): void {
    $tenant = Tenant::factory()->create();
    $event = Event::factory()->for($tenant)->create(['currency' => 'USD']);
    $admin = User::factory()->create();
    $tenant->users()->attach($admin->id, ['role' => TenantRole::Admin->value]);
    $token = (new CreateAdminToken)->handle($admin)->plainTextToken;
    $headers = ['X-Tenant-Id' => (string) $tenant->id];

    $created = $this->withToken($token)->withHeaders($headers)
        ->postJson("/api/v1/admin/events/{$event->id}/ticket-types", [
            'name' => 'General Admission',
            'base_price_minor' => 5000,
            'capacity' => 20,
        ]);

    $created->assertCreated()
        ->assertJsonPath('data.base_price_minor', 5000)
        ->assertJsonPath('data.available_quantity', 20);

    $ticketTypeId = (int) $created->json('data.id');

    // Simulate 5 held + 7 sold = 12 committed
    TicketType::query()->whereKey($ticketTypeId)->update([
        'held_quantity' => 5,
        'sold_quantity' => 7,
    ]);

    // Lowering below 12 must fail with 422
    $this->withToken($token)->withHeaders($headers)
        ->patchJson("/api/v1/admin/events/{$event->id}/ticket-types/{$ticketTypeId}", [
            'capacity' => 11,
        ])
        ->assertUnprocessable()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('errors.capacity.0', 'Capacity cannot be lower than held + sold (12).');

    // Lowering to exact committed count (12) succeeds
    $this->withToken($token)->withHeaders($headers)
        ->patchJson("/api/v1/admin/events/{$event->id}/ticket-types/{$ticketTypeId}", [
            'capacity' => 12,
        ])
        ->assertOk()
        ->assertJsonPath('data.capacity', 12)
        ->assertJsonPath('data.available_quantity', 0);
});

it('returns 404 when accessing another tenant ticket types', function (): void {
    $tenantA = Tenant::factory()->create();
    $tenantB = Tenant::factory()->create();
    $eventB = Event::factory()->for($tenantB)->create();
    $ticketTypeB = TicketType::factory()->for($tenantB)->for($eventB)->create();

    $ownerA = User::factory()->create();
    $tenantA->users()->attach($ownerA->id, ['role' => TenantRole::Owner->value]);
    $token = (new CreateAdminToken)->handle($ownerA)->plainTextToken;
    $headers = ['X-Tenant-Id' => (string) $tenantA->id];

    $this->withToken($token)->withHeaders($headers)
        ->getJson("/api/v1/admin/events/{$eventB->id}/ticket-types")
        ->assertNotFound();

    $this->withToken($token)->withHeaders($headers)
        ->patchJson("/api/v1/admin/events/{$eventB->id}/ticket-types/{$ticketTypeB->id}", ['capacity' => 999])
        ->assertNotFound();

    $this->withToken($token)->withHeaders($headers)
        ->deleteJson("/api/v1/admin/events/{$eventB->id}/ticket-types/{$ticketTypeB->id}")
        ->assertNotFound();
});

it('enforces maximum price and capacity limits in validation', function (): void {
    $tenant = Tenant::factory()->create();
    $event = Event::factory()->for($tenant)->create();
    $admin = User::factory()->create();
    $tenant->users()->attach($admin->id, ['role' => TenantRole::Admin->value]);
    $token = (new CreateAdminToken)->handle($admin)->plainTextToken;
    $headers = ['X-Tenant-Id' => (string) $tenant->id];

    $this->withToken($token)->withHeaders($headers)
        ->postJson("/api/v1/admin/events/{$event->id}/ticket-types", [
            'name' => 'Way Too Expensive',
            'base_price_minor' => 100_000_001,
            'capacity' => 1_000_001,
        ])
        ->assertUnprocessable()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonStructure(['errors' => ['base_price_minor', 'capacity']]);
});

it('validates ticket type sales window against merged old and new values on update', function (): void {
    $tenant = Tenant::factory()->create();
    $event = Event::factory()->for($tenant)->create();
    $ticketType = TicketType::factory()->for($tenant)->for($event)->create([
        'sales_starts_at' => '2027-06-01T10:00:00Z',
        'sales_ends_at' => '2027-06-10T10:00:00Z',
    ]);
    $admin = User::factory()->create();
    $tenant->users()->attach($admin->id, ['role' => TenantRole::Admin->value]);
    $token = (new CreateAdminToken)->handle($admin)->plainTextToken;
    $headers = ['X-Tenant-Id' => (string) $tenant->id];

    // Setting only sales_ends_at <= existing sales_starts_at -> 422
    $this->withToken($token)->withHeaders($headers)
        ->patchJson("/api/v1/admin/events/{$event->id}/ticket-types/{$ticketType->id}", [
            'sales_ends_at' => '2027-06-01T10:00:00Z',
        ])
        ->assertUnprocessable()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonStructure(['errors' => ['sales_ends_at']]);

    // Setting only sales_starts_at >= existing sales_ends_at -> 422
    $this->withToken($token)->withHeaders($headers)
        ->patchJson("/api/v1/admin/events/{$event->id}/ticket-types/{$ticketType->id}", [
            'sales_starts_at' => '2027-06-11T10:00:00Z',
        ])
        ->assertUnprocessable()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonStructure(['errors' => ['sales_ends_at']]);
});
