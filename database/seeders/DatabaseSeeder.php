<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Tenancy\Actions\CreatePartnerToken;
use App\Modules\Tenancy\Enums\TenantRole;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Database\Seeder;

final class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $acme = Tenant::query()->firstOrCreate(
            ['slug' => 'acme-live'],
            ['name' => 'Acme Live', 'default_currency' => 'USD'],
        );

        $horizon = Tenant::query()->firstOrCreate(
            ['slug' => 'horizon-events'],
            ['name' => 'Horizon Events', 'default_currency' => 'EUR'],
        );

        $acmeOwner = User::query()->firstOrCreate(
            ['email' => 'owner@acme.test'],
            ['name' => 'Acme Owner', 'password' => 'password'],
        );

        $acmeViewer = User::query()->firstOrCreate(
            ['email' => 'viewer@acme.test'],
            ['name' => 'Acme Viewer', 'password' => 'password'],
        );

        $horizonAdmin = User::query()->firstOrCreate(
            ['email' => 'admin@horizon.test'],
            ['name' => 'Horizon Admin', 'password' => 'password'],
        );

        $acme->users()->syncWithoutDetaching([
            $acmeOwner->id => ['role' => TenantRole::Owner->value],
            $acmeViewer->id => ['role' => TenantRole::Viewer->value],
        ]);

        $horizon->users()->syncWithoutDetaching([
            $horizonAdmin->id => ['role' => TenantRole::Admin->value],
        ]);

        $createPartnerToken = new CreatePartnerToken;

        if (! $acmeOwner->tokens()->where('name', 'acme-partner-demo')->exists()) {
            $createPartnerToken->handle(
                issuer: $acmeOwner,
                tenant: $acme,
                name: 'acme-partner-demo',
                abilities: ['events:read', 'orders:read', 'orders:write'],
                rateLimitPerMinute: 60,
            );
        }

        if (! $horizonAdmin->tokens()->where('name', 'horizon-partner-demo')->exists()) {
            $createPartnerToken->handle(
                issuer: $horizonAdmin,
                tenant: $horizon,
                name: 'horizon-partner-demo',
                abilities: ['events:read', 'orders:read', 'orders:write'],
                rateLimitPerMinute: 60,
            );
        }
    }
}
