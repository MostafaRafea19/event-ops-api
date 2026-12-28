<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Catalog\Actions\UpdateEvent;
use App\Modules\Catalog\Models\Event;
use App\Modules\Catalog\Models\TicketType;
use App\Modules\Tenancy\Actions\CreateAdminToken;
use App\Modules\Tenancy\Enums\TenantRole;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

it('allows an operator to create, read, update, and delete events in their tenant', function (): void {
    $tenant = Tenant::factory()->create(['default_currency' => 'USD']);
    $operator = User::factory()->create();
    $tenant->users()->attach($operator->id, ['role' => TenantRole::Operator->value]);
    $token = (new CreateAdminToken)->handle($operator)->plainTextToken;

    $created = $this->withToken($token)
        ->withHeader('X-Tenant-Id', (string) $tenant->id)
        ->postJson('/api/v1/admin/events', [
            'title' => 'Riyadh Music Night',
            'slug' => 'riyadh-music-night',
            'status' => 'published',
            'timezone' => 'Asia/Riyadh',
            'currency' => 'SAR',
            'starts_at' => '2027-05-01T19:00:00+03:00',
            'ends_at' => '2027-05-01T23:00:00+03:00',
        ]);

    $created->assertCreated()
        ->assertJsonPath('data.slug', 'riyadh-music-night')
        ->assertJsonPath('data.timezone', 'Asia/Riyadh')
        ->assertJsonPath('data.currency', 'SAR')
        ->assertJsonPath('data.starts_at', '2027-05-01T16:00:00+00:00');

    $eventId = (int) $created->json('data.id');

    $this->withToken($token)
        ->withHeader('X-Tenant-Id', (string) $tenant->id)
        ->getJson('/api/v1/admin/events')
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $this->withToken($token)
        ->withHeader('X-Tenant-Id', (string) $tenant->id)
        ->patchJson("/api/v1/admin/events/{$eventId}", ['title' => 'Riyadh Music Night Updated'])
        ->assertOk()
        ->assertJsonPath('data.title', 'Riyadh Music Night Updated');

    $this->withToken($token)
        ->withHeader('X-Tenant-Id', (string) $tenant->id)
        ->deleteJson("/api/v1/admin/events/{$eventId}")
        ->assertNoContent();
});

it('forbids viewers from creating or modifying events', function (): void {
    $tenant = Tenant::factory()->create();
    $event = Event::factory()->for($tenant)->create();
    $viewer = User::factory()->create();
    $tenant->users()->attach($viewer->id, ['role' => TenantRole::Viewer->value]);
    $token = (new CreateAdminToken)->handle($viewer)->plainTextToken;

    $this->withToken($token)
        ->withHeader('X-Tenant-Id', (string) $tenant->id)
        ->getJson("/api/v1/admin/events/{$event->id}")
        ->assertOk();

    $this->withToken($token)
        ->withHeader('X-Tenant-Id', (string) $tenant->id)
        ->postJson('/api/v1/admin/events', [
            'title' => 'Blocked',
            'timezone' => 'UTC',
            'starts_at' => '2027-05-01T10:00:00Z',
            'ends_at' => '2027-05-01T12:00:00Z',
        ])
        ->assertForbidden()
        ->assertHeader('Content-Type', 'application/problem+json');
});

it('returns 404 problem+json when accessing another tenant event', function (): void {
    $tenantA = Tenant::factory()->create();
    $tenantB = Tenant::factory()->create();
    $eventB = Event::factory()->for($tenantB)->create();

    $ownerA = User::factory()->create();
    $tenantA->users()->attach($ownerA->id, ['role' => TenantRole::Owner->value]);
    $token = (new CreateAdminToken)->handle($ownerA)->plainTextToken;

    $headers = ['X-Tenant-Id' => (string) $tenantA->id];

    $this->withToken($token)->withHeaders($headers)
        ->getJson("/api/v1/admin/events/{$eventB->id}")
        ->assertNotFound()
        ->assertHeader('Content-Type', 'application/problem+json');

    $this->withToken($token)->withHeaders($headers)
        ->patchJson("/api/v1/admin/events/{$eventB->id}", ['title' => 'Hijack'])
        ->assertNotFound()
        ->assertHeader('Content-Type', 'application/problem+json');

    $this->withToken($token)->withHeaders($headers)
        ->deleteJson("/api/v1/admin/events/{$eventB->id}")
        ->assertNotFound()
        ->assertHeader('Content-Type', 'application/problem+json');
});

it('blocks changing event currency once ticket types exist', function (): void {
    $tenant = Tenant::factory()->create();
    $event = Event::factory()->for($tenant)->create(['currency' => 'USD']);
    $owner = User::factory()->create();
    $tenant->users()->attach($owner->id, ['role' => TenantRole::Owner->value]);
    $token = (new CreateAdminToken)->handle($owner)->plainTextToken;
    $headers = ['X-Tenant-Id' => (string) $tenant->id];

    // Before ticket types exist, currency can be changed
    $this->withToken($token)->withHeaders($headers)
        ->patchJson("/api/v1/admin/events/{$event->id}", ['currency' => 'EUR'])
        ->assertOk()
        ->assertJsonPath('data.currency', 'EUR');

    TicketType::factory()->for($tenant)->for($event)->create();

    // Once ticket types exist, changing currency returns 422
    $this->withToken($token)->withHeaders($headers)
        ->patchJson("/api/v1/admin/events/{$event->id}", ['currency' => 'GBP'])
        ->assertUnprocessable()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonStructure(['errors' => ['currency']]);

    // Keeping the same currency while updating title still succeeds
    $this->withToken($token)->withHeaders($headers)
        ->patchJson("/api/v1/admin/events/{$event->id}", ['title' => 'Updated Title', 'currency' => 'EUR'])
        ->assertOk()
        ->assertJsonPath('data.title', 'Updated Title');
});

it('locks the event row with FOR UPDATE before checking ticket types during UpdateEvent', function (): void {
    $tenant = Tenant::factory()->create();
    $event = Event::factory()->for($tenant)->create(['currency' => 'USD']);

    $queries = [];
    DB::listen(static function (QueryExecuted $query) use (&$queries): void {
        $queries[] = strtolower($query->sql);
    });

    (new UpdateEvent)->handle($event, ['currency' => 'EUR']);

    $hasForUpdateLock = array_any(
        $queries,
        static fn (string $sql): bool => str_contains($sql, 'from') && str_contains($sql, 'events') && str_contains($sql, 'for update'),
    );

    expect($hasForUpdateLock)->toBeTrue();
});
