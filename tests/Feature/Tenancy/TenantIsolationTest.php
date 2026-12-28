<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Tenancy\Actions\CreateAdminToken;
use App\Modules\Tenancy\Enums\TenantRole;
use App\Modules\Tenancy\Models\Tenant;

it('resolves tenant context and returns current membership on /admin/me', function (): void {
    $tenant = Tenant::factory()->create();
    $user = User::factory()->create();
    $tenant->users()->attach($user->id, ['role' => TenantRole::Admin->value]);
    $token = (new CreateAdminToken)->handle($user, 'admin')->plainTextToken;

    $this->withToken($token)
        ->withHeader('X-Tenant-Id', (string) $tenant->id)
        ->getJson('/api/v1/admin/me')
        ->assertOk()
        ->assertJsonPath('tenant.id', $tenant->id)
        ->assertJsonPath('role', 'admin');
});

it('returns 400 problem+json when X-Tenant-Id header is missing', function (): void {
    $user = User::factory()->create();
    $token = (new CreateAdminToken)->handle($user, 'admin')->plainTextToken;

    $this->withToken($token)
        ->getJson('/api/v1/admin/me')
        ->assertBadRequest()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('status', 400);
});

it('returns 404 problem+json when accessing another tenant via header or path', function (): void {
    $tenantA = Tenant::factory()->create();
    $tenantB = Tenant::factory()->create();
    $user = User::factory()->create();
    $tenantA->users()->attach($user->id, ['role' => TenantRole::Owner->value]);
    $token = (new CreateAdminToken)->handle($user, 'admin')->plainTextToken;

    // Cross-tenant via X-Tenant-Id header -> 404
    $this->withToken($token)
        ->withHeader('X-Tenant-Id', (string) $tenantB->id)
        ->getJson('/api/v1/admin/me')
        ->assertNotFound()
        ->assertHeader('Content-Type', 'application/problem+json');

    // Cross-tenant via route parameter -> 404
    $this->withToken($token)
        ->withHeader('X-Tenant-Id', (string) $tenantA->id)
        ->getJson("/api/v1/admin/tenants/{$tenantB->id}")
        ->assertNotFound()
        ->assertHeader('Content-Type', 'application/problem+json');

    // Own tenant via route parameter -> 200
    $this->withToken($token)
        ->withHeader('X-Tenant-Id', (string) $tenantA->id)
        ->getJson("/api/v1/admin/tenants/{$tenantA->id}")
        ->assertOk()
        ->assertJsonPath('data.id', $tenantA->id);
});

it('enforces role policies when issuing partner tokens', function (): void {
    $tenant = Tenant::factory()->create();
    $owner = User::factory()->create();
    $viewer = User::factory()->create();

    $tenant->users()->attach($owner->id, ['role' => TenantRole::Owner->value]);
    $tenant->users()->attach($viewer->id, ['role' => TenantRole::Viewer->value]);

    $ownerToken = (new CreateAdminToken)->handle($owner, 'owner')->plainTextToken;
    $viewerToken = (new CreateAdminToken)->handle($viewer, 'viewer')->plainTextToken;

    $payload = [
        'name' => 'checkout-partner',
        'abilities' => ['events:read', 'orders:write'],
        'rate_limit_per_minute' => 30,
    ];

    $this->withToken($viewerToken)
        ->withHeader('X-Tenant-Id', (string) $tenant->id)
        ->postJson('/api/v1/admin/partner-tokens', $payload)
        ->assertForbidden()
        ->assertHeader('Content-Type', 'application/problem+json');

    auth()->forgetGuards();

    $this->withToken($ownerToken)
        ->withHeader('X-Tenant-Id', (string) $tenant->id)
        ->postJson('/api/v1/admin/partner-tokens', $payload)
        ->assertCreated()
        ->assertJsonPath('tenant_id', $tenant->id)
        ->assertJsonPath('abilities', ['events:read', 'orders:write'])
        ->assertJsonPath('rate_limit_per_minute', 30);
});
