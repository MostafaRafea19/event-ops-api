<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Catalog\Models\Event;
use App\Modules\Catalog\Models\TicketType;
use App\Modules\Ordering\Actions\PlaceOrderHold;
use App\Modules\Ordering\DTOs\OrderLineInput;
use App\Modules\Ordering\DTOs\PlaceOrderHoldInput;
use App\Modules\Ordering\Enums\OrderStatus;
use App\Modules\Ordering\Models\Order;
use App\Modules\Tenancy\Actions\CreateAdminToken;
use App\Modules\Tenancy\Enums\TenantRole;
use App\Modules\Tenancy\Models\Tenant;

it('lists orders with filters and cursor pagination, cancels pending orders, and returns sales summary', function (): void {
    $tenantA = Tenant::factory()->create();
    $tenantB = Tenant::factory()->create();

    $operator = User::factory()->create();
    $viewer = User::factory()->create();
    $tenantA->users()->attach($operator->id, ['role' => TenantRole::Operator->value]);
    $tenantA->users()->attach($viewer->id, ['role' => TenantRole::Viewer->value]);

    $operatorToken = (new CreateAdminToken)->handle($operator)->plainTextToken;
    $viewerToken = (new CreateAdminToken)->handle($viewer)->plainTextToken;
    $headers = ['X-Tenant-Id' => (string) $tenantA->id];

    $eventA = Event::factory()->for($tenantA)->published()->create(['currency' => 'USD']);
    $ticketTypeA = TicketType::factory()->for($tenantA)->for($eventA)->create([
        'base_price_minor' => 5000,
        'capacity' => 20,
    ]);

    $eventB = Event::factory()->for($tenantB)->published()->create();
    $orderB = Order::factory()->for($tenantB)->for($eventB)->create();

    $hold = app(PlaceOrderHold::class);
    $order1 = $hold->handle(new PlaceOrderHoldInput($tenantA->id, $eventA->id, 'alice@example.com', [new OrderLineInput($ticketTypeA->id, 2)]));
    $order2 = $hold->handle(new PlaceOrderHoldInput($tenantA->id, $eventA->id, 'bob@example.com', [new OrderLineInput($ticketTypeA->id, 1)]));

    // Filter by customer_email + cursor pagination structure
    $this->withToken($operatorToken)->withHeaders($headers)
        ->getJson("/api/v1/admin/orders?event_id={$eventA->id}&status=pending&customer_email=alice@example.com")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $order1->id)
        ->assertJsonStructure(['data', 'links', 'meta' => ['per_page', 'next_cursor']]);

    // Read own order
    $this->withToken($operatorToken)->withHeaders($headers)
        ->getJson("/api/v1/admin/orders/{$order2->id}")
        ->assertOk()
        ->assertJsonPath('data.id', $order2->id);

    // Cross-tenant read/cancel/summary -> 404
    $this->withToken($operatorToken)->withHeaders($headers)
        ->getJson("/api/v1/admin/orders/{$orderB->id}")
        ->assertNotFound();

    $this->withToken($operatorToken)->withHeaders($headers)
        ->postJson("/api/v1/admin/orders/{$orderB->id}/cancel")
        ->assertNotFound();

    $this->withToken($operatorToken)->withHeaders($headers)
        ->getJson("/api/v1/admin/sales-summary?event_id={$eventB->id}")
        ->assertNotFound();

    // Viewer cannot cancel -> 403
    auth()->forgetGuards();
    $this->withToken($viewerToken)->withHeaders($headers)
        ->postJson("/api/v1/admin/orders/{$order1->id}/cancel")
        ->assertForbidden()
        ->assertHeader('Content-Type', 'application/problem+json');

    // Operator cancels order1 -> 200, releases stock
    auth()->forgetGuards();
    $this->withToken($operatorToken)->withHeaders($headers)
        ->postJson("/api/v1/admin/orders/{$order1->id}/cancel")
        ->assertOk()
        ->assertJsonPath('data.status', OrderStatus::Cancelled->value);

    expect($ticketTypeA->refresh()->held_quantity)->toBe(1);

    // Cancelling already cancelled order -> 409
    $this->withToken($operatorToken)->withHeaders($headers)
        ->postJson("/api/v1/admin/orders/{$order1->id}/cancel")
        ->assertConflict()
        ->assertHeader('Content-Type', 'application/problem+json');

    // Sales summary
    $this->withToken($operatorToken)->withHeaders($headers)
        ->getJson("/api/v1/admin/sales-summary?event_id={$eventA->id}")
        ->assertOk()
        ->assertJsonPath('data.inventory.capacity', 20)
        ->assertJsonPath('data.inventory.held_quantity', 1)
        ->assertJsonPath('data.inventory.sold_quantity', 0)
        ->assertJsonPath('data.inventory.available_quantity', 19);
});
