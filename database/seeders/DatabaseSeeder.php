<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Catalog\Enums\EventStatus;
use App\Modules\Catalog\Enums\PriceRuleType;
use App\Modules\Catalog\Models\Event;
use App\Modules\Catalog\Models\PriceRule;
use App\Modules\Catalog\Models\TicketType;
use App\Modules\Tenancy\Actions\CreatePartnerToken;
use App\Modules\Tenancy\Enums\TenantRole;
use App\Modules\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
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

        $now = CarbonImmutable::now('UTC');

        $acmeEvent = Event::query()->firstOrCreate(
            ['tenant_id' => $acme->id, 'slug' => 'summit-2027'],
            [
                'title' => 'Acme Tech Summit 2027',
                'status' => EventStatus::Published,
                'timezone' => 'America/New_York',
                'currency' => 'USD',
                'starts_at' => $now->addDays(30)->startOfHour(),
                'ends_at' => $now->addDays(30)->startOfHour()->addHours(8),
            ],
        );

        $ga = TicketType::query()->firstOrCreate(
            ['tenant_id' => $acme->id, 'event_id' => $acmeEvent->id, 'name' => 'General Admission'],
            ['base_price_minor' => 5000, 'currency' => 'USD', 'capacity' => 200],
        );

        TicketType::query()->firstOrCreate(
            ['tenant_id' => $acme->id, 'event_id' => $acmeEvent->id, 'name' => 'VIP Pass'],
            ['base_price_minor' => 15000, 'currency' => 'USD', 'capacity' => 40],
        );

        PriceRule::query()->firstOrCreate(
            ['tenant_id' => $acme->id, 'event_id' => $acmeEvent->id, 'name' => 'Early Bird GA'],
            [
                'ticket_type_id' => $ga->id,
                'type' => PriceRuleType::EarlyBird,
                'override_price_minor' => 3900,
                'starts_at' => $now->subDay(),
                'ends_at' => $now->addDays(14),
                'is_active' => true,
            ],
        );

        PriceRule::query()->firstOrCreate(
            ['tenant_id' => $acme->id, 'event_id' => $acmeEvent->id, 'code' => 'WELCOME10'],
            [
                'type' => PriceRuleType::PercentagePromo,
                'name' => 'Welcome 10% Off',
                'discount_percent' => 10,
                'is_active' => true,
            ],
        );

        $horizonEvent = Event::query()->firstOrCreate(
            ['tenant_id' => $horizon->id, 'slug' => 'berlin-nights-2027'],
            [
                'title' => 'Berlin Nights 2027',
                'status' => EventStatus::Published,
                'timezone' => 'Europe/Berlin',
                'currency' => 'EUR',
                'starts_at' => $now->addDays(45)->startOfHour(),
                'ends_at' => $now->addDays(45)->startOfHour()->addHours(6),
            ],
        );

        TicketType::query()->firstOrCreate(
            ['tenant_id' => $horizon->id, 'event_id' => $horizonEvent->id, 'name' => 'Standard Entry'],
            ['base_price_minor' => 4500, 'currency' => 'EUR', 'capacity' => 150],
        );
    }
}
