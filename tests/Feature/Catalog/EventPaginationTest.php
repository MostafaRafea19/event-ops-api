<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Catalog\Enums\EventStatus;
use App\Modules\Catalog\Models\Event;
use App\Modules\Tenancy\Actions\CreateAdminToken;
use App\Modules\Tenancy\Actions\CreatePartnerToken;
use App\Modules\Tenancy\Enums\TenantRole;
use App\Modules\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('cursor-paginates admin and partner event lists without skipping or repeating events sharing starts_at', function (): void {
    $tenant = Tenant::factory()->create();
    $owner = User::factory()->create();
    $tenant->users()->attach($owner->id, ['role' => TenantRole::Owner->value]);

    $adminToken = app(CreateAdminToken::class)->handle($owner, 'test')->plainTextToken;
    $partnerToken = app(CreatePartnerToken::class)->handle($owner, $tenant, 'partner', ['events:read'], 120)->plainTextToken;

    $sharedStartsAt = CarbonImmutable::parse('2026-09-01 18:00:00', 'UTC');
    $expectedIds = [];

    for ($i = 1; $i <= 30; $i++) {
        $event = Event::factory()->for($tenant)->create([
            'status' => EventStatus::Published,
            'starts_at' => $sharedStartsAt,
            'ends_at' => $sharedStartsAt->addHours(3),
        ]);
        $expectedIds[] = $event->id;
    }

    sort($expectedIds);

    // Admin event list across pages
    $adminHeaders = [
        'Authorization' => "Bearer {$adminToken}",
        'X-Tenant-Id' => (string) $tenant->id,
    ];

    $adminCollected = [];
    $nextUrl = '/api/v1/admin/events';
    $pages = 0;

    while ($nextUrl !== null) {
        $pages++;
        $response = $this->withHeaders($adminHeaders)->getJson($nextUrl)->assertOk();
        /** @var list<array{id: int}> $data */
        $data = $response->json('data');
        foreach ($data as $row) {
            $adminCollected[] = $row['id'];
        }
        $nextUrl = $response->json('links.next');
    }

    expect($pages)->toBeGreaterThan(1)
        ->and($adminCollected)->toHaveCount(30)
        ->and(array_values(array_unique($adminCollected)))->toHaveCount(30)
        ->and($adminCollected)->toBe($expectedIds);

    auth()->forgetGuards();

    // Partner event list across pages
    $partnerHeaders = [
        'Authorization' => "Bearer {$partnerToken}",
    ];

    $partnerCollected = [];
    $nextUrl = '/api/v1/partner/events';
    $partnerPages = 0;

    while ($nextUrl !== null) {
        $partnerPages++;
        $response = $this->withHeaders($partnerHeaders)->getJson($nextUrl)->assertOk();
        /** @var list<array{id: int}> $data */
        $data = $response->json('data');
        foreach ($data as $row) {
            $partnerCollected[] = $row['id'];
        }
        $nextUrl = $response->json('links.next');
    }

    expect($partnerPages)->toBeGreaterThan(1)
        ->and($partnerCollected)->toHaveCount(30)
        ->and(array_values(array_unique($partnerCollected)))->toHaveCount(30)
        ->and($partnerCollected)->toBe($expectedIds);
});
