<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Catalog\Enums\PriceRuleType;
use App\Modules\Catalog\Models\Event;
use App\Modules\Catalog\Models\PriceRule;
use App\Modules\Catalog\Models\TicketType;
use App\Modules\Tenancy\Actions\CreatePartnerToken;
use App\Modules\Tenancy\Enums\TenantRole;
use App\Modules\Tenancy\Models\Tenant;

it('lists only published events for the partner tenant and returns live availability with early-bird pricing', function (): void {
    $tenantA = Tenant::factory()->create();
    $tenantB = Tenant::factory()->create();
    $ownerA = User::factory()->create();
    $tenantA->users()->attach($ownerA->id, ['role' => TenantRole::Owner->value]);

    $publishedA = Event::factory()->for($tenantA)->published()->create();
    $draftA = Event::factory()->for($tenantA)->create();
    $publishedB = Event::factory()->for($tenantB)->published()->create();

    $ticketType = TicketType::factory()->for($tenantA)->for($publishedA)->create([
        'base_price_minor' => 5000,
        'capacity' => 50,
        'held_quantity' => 5,
        'sold_quantity' => 10,
    ]);

    PriceRule::factory()->for($tenantA)->for($publishedA)->create([
        'ticket_type_id' => $ticketType->id,
        'type' => PriceRuleType::EarlyBird,
        'override_price_minor' => 3800,
        'starts_at' => now()->subHour(),
        'ends_at' => now()->addHour(),
        'is_active' => true,
    ]);

    $partnerToken = (new CreatePartnerToken)->handle(
        issuer: $ownerA,
        tenant: $tenantA,
        name: 'catalog-reader',
        abilities: ['events:read'],
    )->plainTextToken;

    $this->withToken($partnerToken)
        ->getJson('/api/v1/partner/events')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $publishedA->id);

    $this->withToken($partnerToken)
        ->getJson("/api/v1/partner/events/{$publishedA->id}/availability")
        ->assertOk()
        ->assertJsonPath('ticket_types.0.base_price_minor', 5000)
        ->assertJsonPath('ticket_types.0.effective_price_minor', 3800)
        ->assertJsonPath('ticket_types.0.available_quantity', 35);

    // Draft event in own tenant -> 404
    $this->withToken($partnerToken)
        ->getJson("/api/v1/partner/events/{$draftA->id}/availability")
        ->assertNotFound();

    // Published event in another tenant -> 404
    $this->withToken($partnerToken)
        ->getJson("/api/v1/partner/events/{$publishedB->id}/availability")
        ->assertNotFound();
});
