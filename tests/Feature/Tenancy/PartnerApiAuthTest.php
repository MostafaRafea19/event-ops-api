<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Tenancy\Actions\CreatePartnerToken;
use App\Modules\Tenancy\Enums\TenantRole;
use App\Modules\Tenancy\Models\Tenant;

it('allows a partner token with the required ability to access partner routes', function (): void {
    $tenant = Tenant::factory()->create();
    $owner = User::factory()->create();
    $tenant->users()->attach($owner->id, ['role' => TenantRole::Owner->value]);

    $partnerToken = (new CreatePartnerToken)->handle(
        issuer: $owner,
        tenant: $tenant,
        name: 'read-only-partner',
        abilities: ['events:read'],
        rateLimitPerMinute: 60,
    )->plainTextToken;

    $this->withToken($partnerToken)
        ->getJson('/api/v1/partner/ping')
        ->assertOk()
        ->assertJsonPath('status', 'ok')
        ->assertJsonPath('tenant.id', $tenant->id)
        ->assertJsonPath('abilities', ['events:read']);
});

it('rejects a partner token missing the required ability with 403 problem+json', function (): void {
    $tenant = Tenant::factory()->create();
    $owner = User::factory()->create();
    $tenant->users()->attach($owner->id, ['role' => TenantRole::Owner->value]);

    $partnerToken = (new CreatePartnerToken)->handle(
        issuer: $owner,
        tenant: $tenant,
        name: 'orders-only-partner',
        abilities: ['orders:read'],
    )->plainTextToken;

    $this->withToken($partnerToken)
        ->getJson('/api/v1/partner/ping')
        ->assertForbidden()
        ->assertHeader('Content-Type', 'application/problem+json');
});

it('prevents cross-use between admin tokens and partner tokens', function (): void {
    $tenant = Tenant::factory()->create();
    $owner = User::factory()->create();
    $tenant->users()->attach($owner->id, ['role' => TenantRole::Owner->value]);

    $adminToken = $owner->createToken('admin')->plainTextToken;
    $partnerToken = (new CreatePartnerToken)->handle(
        issuer: $owner,
        tenant: $tenant,
        name: 'partner',
        abilities: ['events:read'],
    )->plainTextToken;

    // Admin token cannot call partner endpoints
    $this->withToken($adminToken)
        ->getJson('/api/v1/partner/ping')
        ->assertForbidden()
        ->assertHeader('Content-Type', 'application/problem+json');

    auth()->forgetGuards();

    // Partner token cannot call admin endpoints
    $this->withToken($partnerToken)
        ->withHeader('X-Tenant-Id', (string) $tenant->id)
        ->getJson('/api/v1/admin/me')
        ->assertForbidden()
        ->assertHeader('Content-Type', 'application/problem+json');
});

it('enforces independent per-client rate limits on partner tokens', function (): void {
    $tenant = Tenant::factory()->create();
    $owner = User::factory()->create();
    $tenant->users()->attach($owner->id, ['role' => TenantRole::Owner->value]);

    $action = new CreatePartnerToken;

    $clientAToken = $action->handle(
        issuer: $owner,
        tenant: $tenant,
        name: 'client-a',
        abilities: ['events:read'],
        rateLimitPerMinute: 2,
    )->plainTextToken;

    $clientBToken = $action->handle(
        issuer: $owner,
        tenant: $tenant,
        name: 'client-b',
        abilities: ['events:read'],
        rateLimitPerMinute: 2,
    )->plainTextToken;

    // Client A: 2 requests succeed, 3rd is rate-limited
    $this->withToken($clientAToken)->getJson('/api/v1/partner/ping')->assertOk();
    $this->withToken($clientAToken)->getJson('/api/v1/partner/ping')->assertOk();
    $this->withToken($clientAToken)
        ->getJson('/api/v1/partner/ping')
        ->assertTooManyRequests()
        ->assertHeader('Content-Type', 'application/problem+json');

    auth()->forgetGuards();

    // Client B has its own bucket and still succeeds
    $this->withToken($clientBToken)->getJson('/api/v1/partner/ping')->assertOk();
});
