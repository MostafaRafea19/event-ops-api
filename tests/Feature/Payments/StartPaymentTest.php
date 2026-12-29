<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Catalog\Models\Event;
use App\Modules\Catalog\Models\PriceRule;
use App\Modules\Catalog\Models\TicketType;
use App\Modules\Ordering\Actions\CancelOrder;
use App\Modules\Ordering\Actions\PlaceOrderHold;
use App\Modules\Ordering\DTOs\OrderLineInput;
use App\Modules\Ordering\DTOs\PlaceOrderHoldInput;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Tenancy\Actions\CreatePartnerToken;
use App\Modules\Tenancy\Enums\TenantRole;
use App\Modules\Tenancy\Models\Tenant;

it('starts a payment for a pending order and rejects zero-total, cancelled, or cross-tenant orders', function (): void {
    $tenantA = Tenant::factory()->create();
    $tenantB = Tenant::factory()->create();
    $ownerA = User::factory()->create();
    $tenantA->users()->attach($ownerA->id, ['role' => TenantRole::Owner->value]);

    $tokenA = (new CreatePartnerToken)->handle($ownerA, $tenantA, 'partner-a', ['orders:write', 'orders:read'])->plainTextToken;

    $eventA = Event::factory()->for($tenantA)->published()->create(['currency' => 'USD']);
    $ticketA = TicketType::factory()->for($tenantA)->for($eventA)->create([
        'base_price_minor' => 5000,
        'capacity' => 20,
    ]);
    PriceRule::factory()->for($tenantA)->for($eventA)->create([
        'code' => 'FREE100',
        'discount_percent' => 100,
        'is_active' => true,
    ]);

    $eventB = Event::factory()->for($tenantB)->published()->create();
    $ticketB = TicketType::factory()->for($tenantB)->for($eventB)->create(['capacity' => 10]);

    $hold = app(PlaceOrderHold::class);
    $pendingOrder = $hold->handle(new PlaceOrderHoldInput($tenantA->id, $eventA->id, 'a@example.com', [new OrderLineInput($ticketA->id, 2)]));
    $zeroOrder = $hold->handle(new PlaceOrderHoldInput($tenantA->id, $eventA->id, 'free@example.com', [new OrderLineInput($ticketA->id, 1)], promoCode: 'FREE100'));
    $cancelledOrder = $hold->handle(new PlaceOrderHoldInput($tenantA->id, $eventA->id, 'c@example.com', [new OrderLineInput($ticketA->id, 1)]));
    app(CancelOrder::class)->handle($tenantA->id, $cancelledOrder->id);
    $orderB = $hold->handle(new PlaceOrderHoldInput($tenantB->id, $eventB->id, 'b@example.com', [new OrderLineInput($ticketB->id, 1)]));

    // Pending order -> 201
    $this->withToken($tokenA)
        ->postJson("/api/v1/partner/orders/{$pendingOrder->id}/payments")
        ->assertCreated()
        ->assertJsonPath('data.order_id', $pendingOrder->id)
        ->assertJsonPath('data.provider', 'fake')
        ->assertJsonPath('data.status', PaymentStatus::Pending->value)
        ->assertJsonPath('data.amount_minor', 10000)
        ->assertJsonPath('data.currency', 'USD');

    // Zero-total order -> 422
    $this->withToken($tokenA)
        ->postJson("/api/v1/partner/orders/{$zeroOrder->id}/payments")
        ->assertUnprocessable()
        ->assertHeader('Content-Type', 'application/problem+json');

    // Cancelled order -> 422
    $this->withToken($tokenA)
        ->postJson("/api/v1/partner/orders/{$cancelledOrder->id}/payments")
        ->assertUnprocessable()
        ->assertHeader('Content-Type', 'application/problem+json');

    // Cross-tenant order -> 404
    $this->withToken($tokenA)
        ->postJson("/api/v1/partner/orders/{$orderB->id}/payments")
        ->assertNotFound()
        ->assertHeader('Content-Type', 'application/problem+json');
});
