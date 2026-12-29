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
use App\Modules\Ordering\Models\Order;
use App\Modules\Payments\Actions\StartPayment;
use App\Modules\Payments\Contracts\PaymentGateway;
use App\Modules\Payments\DTOs\ParsedWebhookEvent;
use App\Modules\Payments\DTOs\PaymentIntentResult;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\PaymentNotAllowedException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Tenancy\Actions\CreatePartnerToken;
use App\Modules\Tenancy\Enums\TenantRole;
use App\Modules\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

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

it('rejects starting a payment on an overdue pending order', function (): void {
    $t0 = CarbonImmutable::now('UTC')->subMinutes(15);
    $tenant = Tenant::factory()->create();
    $event = Event::factory()->for($tenant)->published()->create();
    $ticket = TicketType::factory()->for($tenant)->for($event)->create(['base_price_minor' => 5000, 'capacity' => 10]);

    $overdueOrder = app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenant->id,
        eventId: $event->id,
        customerEmail: 'overdue@example.com',
        lines: [new OrderLineInput($ticket->id, 1)],
        now: $t0,
    ));

    expect(fn (): Payment => app(StartPayment::class)->handle($tenant->id, $overdueOrder->id))
        ->toThrow(PaymentNotAllowedException::class);

    expect(Payment::query()->count())->toBe(0);
});

it('returns the existing pending payment instead of creating a duplicate', function (): void {
    $tenant = Tenant::factory()->create();
    $event = Event::factory()->for($tenant)->published()->create();
    $ticket = TicketType::factory()->for($tenant)->for($event)->create(['base_price_minor' => 5000, 'capacity' => 10]);

    $order = app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenant->id,
        eventId: $event->id,
        customerEmail: 'repeat@example.com',
        lines: [new OrderLineInput($ticket->id, 1)],
    ));

    $first = app(StartPayment::class)->handle($tenant->id, $order->id);
    $second = app(StartPayment::class)->handle($tenant->id, $order->id);

    expect($second->id)->toBe($first->id)
        ->and($second->provider_payment_id)->toBe($first->provider_payment_id)
        ->and(Payment::query()->where('order_id', $order->id)->count())->toBe(1);
});

it('saves the payment row first and calls the gateway outside any database transaction', function (): void {
    $tenant = Tenant::factory()->create();
    $event = Event::factory()->for($tenant)->published()->create();
    $ticket = TicketType::factory()->for($tenant)->for($event)->create(['base_price_minor' => 5000, 'capacity' => 10]);

    $order = app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenant->id,
        eventId: $event->id,
        customerEmail: 'tx-check@example.com',
        lines: [new OrderLineInput($ticket->id, 1)],
    ));

    $baselineTxLevel = DB::transactionLevel();
    $observedTxLevel = null;
    $rowExistedBeforeGateway = false;
    $providerRefWasNullBeforeGateway = false;

    $spyGateway = new class($observedTxLevel, $rowExistedBeforeGateway, $providerRefWasNullBeforeGateway) implements PaymentGateway
    {
        public function __construct(
            private ?int &$observedTxLevel,
            private bool &$rowExistedBeforeGateway,
            private bool &$providerRefWasNullBeforeGateway,
        ) {}

        public function provider(): string
        {
            return 'fake';
        }

        public function createPaymentIntent(Order $order, string $idempotencyKey): PaymentIntentResult
        {
            $this->observedTxLevel = DB::transactionLevel();
            $existing = Payment::query()->where('order_id', $order->id)->first();
            $this->rowExistedBeforeGateway = $existing !== null;
            $this->providerRefWasNullBeforeGateway = $existing !== null && $existing->provider_payment_id === null;

            return new PaymentIntentResult(
                provider: 'fake',
                providerPaymentId: 'fake_pay_spy_123',
                checkoutUrl: 'https://fake-pay.local/checkout/fake_pay_spy_123',
                rawPayload: ['ok' => true],
            );
        }

        public function verifyWebhookSignature(string $rawBody, string $signatureHeader, string $timestampHeader, CarbonImmutable $now): bool
        {
            return false;
        }

        public function parseWebhookEvent(string $rawBody): ParsedWebhookEvent
        {
            throw new LogicException('Not used');
        }
    };

    $payment = (new StartPayment($spyGateway))->handle($tenant->id, $order->id);

    expect($observedTxLevel)->toBe($baselineTxLevel)
        ->and($rowExistedBeforeGateway)->toBeTrue()
        ->and($providerRefWasNullBeforeGateway)->toBeTrue()
        ->and($payment->refresh()->provider_payment_id)->toBe('fake_pay_spy_123');
});

it('completes an incomplete pending payment instead of returning an empty checkout_url', function (): void {
    $tenant = Tenant::factory()->create();
    $owner = User::factory()->create();
    $tenant->users()->attach($owner->id, ['role' => TenantRole::Owner->value]);
    $token = (new CreatePartnerToken)->handle($owner, $tenant, 'partner-retry', ['orders:write'])->plainTextToken;

    $event = Event::factory()->for($tenant)->published()->create(['currency' => 'USD']);
    $ticket = TicketType::factory()->for($tenant)->for($event)->create(['base_price_minor' => 5000, 'capacity' => 10]);

    $order = app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenant->id,
        eventId: $event->id,
        customerEmail: 'incomplete@example.com',
        lines: [new OrderLineInput($ticket->id, 1)],
    ));

    // Simulate a prior call that saved the pending row and crashed before the gateway replied
    $incomplete = Payment::query()->create([
        'tenant_id' => $tenant->id,
        'order_id' => $order->id,
        'provider' => 'fake',
        'provider_payment_id' => null,
        'status' => PaymentStatus::Pending,
        'amount_minor' => $order->total_minor,
        'currency' => $order->currency,
        'checkout_url' => null,
        'raw_payload' => null,
    ]);

    $response = $this->withToken($token)
        ->postJson("/api/v1/partner/orders/{$order->id}/payments")
        ->assertCreated()
        ->assertJsonPath('data.id', $incomplete->id);

    expect($response->json('data.provider_payment_id'))->toBeString()->not->toBeEmpty()
        ->and($response->json('data.checkout_url'))->toBeString()->not->toBeEmpty()
        ->and(Payment::query()->where('order_id', $order->id)->count())->toBe(1);
});

it('retries safely after a gateway error using the same payment id as gateway idempotency key', function (): void {
    $tenant = Tenant::factory()->create();
    $event = Event::factory()->for($tenant)->published()->create(['currency' => 'USD']);
    $ticket = TicketType::factory()->for($tenant)->for($event)->create(['base_price_minor' => 5000, 'capacity' => 10]);

    $order = app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenant->id,
        eventId: $event->id,
        customerEmail: 'retry-idem@example.com',
        lines: [new OrderLineInput($ticket->id, 1)],
    ));

    $seenKeys = [];
    $attempts = 0;

    $flakyGateway = new class($seenKeys, $attempts) implements PaymentGateway
    {
        /** @param list<string> $seenKeys */
        public function __construct(
            private array &$seenKeys,
            private int &$attempts,
        ) {}

        public function provider(): string
        {
            return 'fake';
        }

        public function createPaymentIntent(Order $order, string $idempotencyKey): PaymentIntentResult
        {
            $this->attempts++;
            $this->seenKeys[] = $idempotencyKey;

            if ($this->attempts === 1) {
                throw new RuntimeException('Simulated gateway timeout');
            }

            return new PaymentIntentResult(
                provider: 'fake',
                providerPaymentId: 'fake_pay_'.substr(hash('sha256', $idempotencyKey), 0, 16),
                checkoutUrl: 'https://fake-pay.local/checkout/recovered',
                rawPayload: ['idempotency_key' => $idempotencyKey],
            );
        }

        public function verifyWebhookSignature(string $rawBody, string $signatureHeader, string $timestampHeader, CarbonImmutable $now): bool
        {
            return false;
        }

        public function parseWebhookEvent(string $rawBody): ParsedWebhookEvent
        {
            throw new LogicException('Not used');
        }
    };

    $startPayment = new StartPayment($flakyGateway);

    // Attempt 1 fails at gateway
    expect(fn (): Payment => $startPayment->handle($tenant->id, $order->id))
        ->toThrow(RuntimeException::class, 'Simulated gateway timeout');

    // Attempt 2 reuses the same payment row and passes the exact same idempotency key
    $payment = $startPayment->handle($tenant->id, $order->id);

    expect(Payment::query()->where('order_id', $order->id)->count())->toBe(1)
        ->and($seenKeys)->toHaveCount(2)
        ->and($seenKeys[0])->toBe("payment:{$payment->id}")
        ->and($seenKeys[1])->toBe("payment:{$payment->id}")
        ->and($payment->status)->toBe(PaymentStatus::Pending)
        ->and($payment->provider_payment_id)->not->toBeNull()
        ->and($payment->checkout_url)->toBe('https://fake-pay.local/checkout/recovered');
});
