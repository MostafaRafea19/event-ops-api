<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Tenancy\Enums\TenantRole;
use App\Modules\Tenancy\Models\Tenant;

it('authenticates an admin user and returns a bearer token with tenant memberships', function (): void {
    $tenant = Tenant::factory()->create(['name' => 'Acme Live', 'slug' => 'acme-live']);
    $user = User::factory()->create(['email' => 'owner@acme.test', 'password' => 'secret-pass']);
    $tenant->users()->attach($user->id, ['role' => TenantRole::Owner->value]);

    $response = $this->postJson('/api/v1/auth/login', [
        'email' => 'owner@acme.test',
        'password' => 'secret-pass',
    ]);

    $response->assertOk()
        ->assertJsonPath('token_type', 'Bearer')
        ->assertJsonPath('user.email', 'owner@acme.test')
        ->assertJsonPath('tenants.0.id', $tenant->id)
        ->assertJsonPath('tenants.0.role', 'owner');

    expect($response->json('token'))->toBeString()->not->toBeEmpty();
});

it('returns 401 problem+json on invalid credentials', function (): void {
    User::factory()->create(['email' => 'owner@acme.test', 'password' => 'secret-pass']);

    $response = $this->postJson('/api/v1/auth/login', [
        'email' => 'owner@acme.test',
        'password' => 'wrong-pass',
    ]);

    $response->assertUnauthorized()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('status', 401)
        ->assertJsonPath('title', 'Unauthorized');
});

it('returns 422 problem+json on validation error', function (): void {
    $response = $this->postJson('/api/v1/auth/login', [
        'email' => 'not-an-email',
    ]);

    $response->assertUnprocessable()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('status', 422)
        ->assertJsonStructure(['type', 'title', 'status', 'detail', 'errors' => ['email', 'password']]);
});

it('returns 401 problem+json when unauthenticated', function (): void {
    $response = $this->getJson('/api/v1/admin/me');

    $response->assertUnauthorized()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('status', 401);
});

it('revokes the current token on logout', function (): void {
    $user = User::factory()->create();
    $token = $user->createToken('test-device', ['*'])->plainTextToken;

    $this->withToken($token)
        ->postJson('/api/v1/auth/logout')
        ->assertNoContent();

    expect($user->tokens()->count())->toBe(0);
});
