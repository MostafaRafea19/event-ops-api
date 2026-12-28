<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Catalog\Models\Event;
use App\Modules\Catalog\Models\PriceRule;
use App\Modules\Catalog\Models\TicketType;
use App\Modules\Tenancy\Actions\CreateAdminToken;
use App\Modules\Tenancy\Enums\TenantRole;
use App\Modules\Tenancy\Models\Tenant;

it('creates and updates early-bird and percentage promo rules', function (): void {
    $tenant = Tenant::factory()->create();
    $event = Event::factory()->for($tenant)->create();
    $ticketType = TicketType::factory()->for($tenant)->for($event)->create();

    $admin = User::factory()->create();
    $tenant->users()->attach($admin->id, ['role' => TenantRole::Admin->value]);
    $token = (new CreateAdminToken)->handle($admin)->plainTextToken;
    $headers = ['X-Tenant-Id' => (string) $tenant->id];

    $earlyBird = $this->withToken($token)->withHeaders($headers)
        ->postJson("/api/v1/admin/events/{$event->id}/price-rules", [
            'ticket_type_id' => $ticketType->id,
            'type' => 'early_bird',
            'name' => 'Early Bird GA',
            'override_price_minor' => 3500,
            'starts_at' => '2027-01-01T00:00:00Z',
            'ends_at' => '2027-01-15T23:59:59Z',
        ]);

    $earlyBird->assertCreated()
        ->assertJsonPath('data.type', 'early_bird')
        ->assertJsonPath('data.override_price_minor', 3500);

    $promo = $this->withToken($token)->withHeaders($headers)
        ->postJson("/api/v1/admin/events/{$event->id}/price-rules", [
            'type' => 'percentage_promo',
            'name' => 'VIP 15%',
            'code' => 'vip15',
            'discount_percent' => 15,
        ]);

    $promo->assertCreated()
        ->assertJsonPath('data.code', 'VIP15')
        ->assertJsonPath('data.discount_percent', 15);

    // Duplicate promo code (case-insensitive) in same event must return 422
    $this->withToken($token)->withHeaders($headers)
        ->postJson("/api/v1/admin/events/{$event->id}/price-rules", [
            'type' => 'percentage_promo',
            'name' => 'Duplicate Promo',
            'code' => 'VIP15',
            'discount_percent' => 20,
        ])
        ->assertUnprocessable()
        ->assertHeader('Content-Type', 'application/problem+json');
});

it('rejects attaching a price rule to another tenant or another event ticket type', function (): void {
    $tenantA = Tenant::factory()->create();
    $tenantB = Tenant::factory()->create();

    $eventA1 = Event::factory()->for($tenantA)->create();
    $eventA2 = Event::factory()->for($tenantA)->create();
    $ticketTypeA2 = TicketType::factory()->for($tenantA)->for($eventA2)->create();

    $eventB = Event::factory()->for($tenantB)->create();
    $ticketTypeB = TicketType::factory()->for($tenantB)->for($eventB)->create();

    $ownerA = User::factory()->create();
    $tenantA->users()->attach($ownerA->id, ['role' => TenantRole::Owner->value]);
    $token = (new CreateAdminToken)->handle($ownerA)->plainTextToken;
    $headers = ['X-Tenant-Id' => (string) $tenantA->id];

    // Another tenant's ticket type
    $this->withToken($token)->withHeaders($headers)
        ->postJson("/api/v1/admin/events/{$eventA1->id}/price-rules", [
            'ticket_type_id' => $ticketTypeB->id,
            'type' => 'early_bird',
            'name' => 'Cross-tenant hijack',
            'override_price_minor' => 1000,
        ])
        ->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['ticket_type_id']]);

    // Same tenant, different event's ticket type
    $this->withToken($token)->withHeaders($headers)
        ->postJson("/api/v1/admin/events/{$eventA1->id}/price-rules", [
            'ticket_type_id' => $ticketTypeA2->id,
            'type' => 'early_bird',
            'name' => 'Cross-event hijack',
            'override_price_minor' => 1000,
        ])
        ->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['ticket_type_id']]);
});

it('returns 404 when accessing another tenant price rules', function (): void {
    $tenantA = Tenant::factory()->create();
    $tenantB = Tenant::factory()->create();
    $eventB = Event::factory()->for($tenantB)->create();
    $ruleB = PriceRule::factory()->for($tenantB)->for($eventB)->create();

    $ownerA = User::factory()->create();
    $tenantA->users()->attach($ownerA->id, ['role' => TenantRole::Owner->value]);
    $token = (new CreateAdminToken)->handle($ownerA)->plainTextToken;
    $headers = ['X-Tenant-Id' => (string) $tenantA->id];

    $this->withToken($token)->withHeaders($headers)
        ->getJson("/api/v1/admin/events/{$eventB->id}/price-rules")
        ->assertNotFound();

    $this->withToken($token)->withHeaders($headers)
        ->patchJson("/api/v1/admin/events/{$eventB->id}/price-rules/{$ruleB->id}", ['is_active' => false])
        ->assertNotFound();

    $this->withToken($token)->withHeaders($headers)
        ->deleteJson("/api/v1/admin/events/{$eventB->id}/price-rules/{$ruleB->id}")
        ->assertNotFound();
});

it('returns 422 for invalid price rule field combinations and equal start/end windows', function (): void {
    $tenant = Tenant::factory()->create();
    $event = Event::factory()->for($tenant)->create();
    $ticketType = TicketType::factory()->for($tenant)->for($event)->create();
    $owner = User::factory()->create();
    $tenant->users()->attach($owner->id, ['role' => TenantRole::Owner->value]);
    $token = (new CreateAdminToken)->handle($owner)->plainTextToken;
    $headers = ['X-Tenant-Id' => (string) $tenant->id];

    // early_bird without ticket_type_id -> 422
    $this->withToken($token)->withHeaders($headers)
        ->postJson("/api/v1/admin/events/{$event->id}/price-rules", [
            'type' => 'early_bird',
            'name' => 'Missing Ticket Type',
            'override_price_minor' => 3000,
        ])
        ->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['ticket_type_id']]);

    // early_bird with code or discount_percent -> 422
    $this->withToken($token)->withHeaders($headers)
        ->postJson("/api/v1/admin/events/{$event->id}/price-rules", [
            'ticket_type_id' => $ticketType->id,
            'type' => 'early_bird',
            'name' => 'Early Bird With Promo Fields',
            'override_price_minor' => 3000,
            'code' => 'NOPE',
            'discount_percent' => 10,
        ])
        ->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['code', 'discount_percent']]);

    // percentage_promo with override_price_minor -> 422
    $this->withToken($token)->withHeaders($headers)
        ->postJson("/api/v1/admin/events/{$event->id}/price-rules", [
            'type' => 'percentage_promo',
            'name' => 'Promo With Override',
            'code' => 'SAVE10',
            'discount_percent' => 10,
            'override_price_minor' => 2500,
        ])
        ->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['override_price_minor']]);

    // ends_at equal to starts_at -> 422
    $this->withToken($token)->withHeaders($headers)
        ->postJson("/api/v1/admin/events/{$event->id}/price-rules", [
            'ticket_type_id' => $ticketType->id,
            'type' => 'early_bird',
            'name' => 'Zero Length Window',
            'override_price_minor' => 3000,
            'starts_at' => '2027-01-01T00:00:00Z',
            'ends_at' => '2027-01-01T00:00:00Z',
        ])
        ->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['ends_at']]);

    // override_price_minor exceeding max -> 422
    $this->withToken($token)->withHeaders($headers)
        ->postJson("/api/v1/admin/events/{$event->id}/price-rules", [
            'ticket_type_id' => $ticketType->id,
            'type' => 'early_bird',
            'name' => 'Over Max Price',
            'override_price_minor' => 100_000_001,
        ])
        ->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['override_price_minor']]);
});
