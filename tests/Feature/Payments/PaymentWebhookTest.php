<?php

declare(strict_types=1);

use App\Modules\Catalog\Models\Event;
use App\Modules\Catalog\Models\TicketType;
use App\Modules\Ordering\Actions\CancelOrder;
use App\Modules\Ordering\Actions\ExpireOverdueOrders;
use App\Modules\Ordering\Actions\PlaceOrderHold;
use App\Modules\Ordering\DTOs\OrderLineInput;
use App\Modules\Ordering\DTOs\PlaceOrderHoldInput;
use App\Modules\Ordering\Enums\OrderStatus;
use App\Modules\Payments\Actions\ProcessWebhookEvent;
use App\Modules\Payments\Actions\RecoverUnprocessedWebhooks;
use App\Modules\Payments\Actions\StartPayment;
use App\Modules\Payments\Contracts\PaymentGateway;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Enums\WebhookEventStatus;
use App\Modules\Payments\Gateways\FakeGateway;
use App\Modules\Payments\Jobs\ProcessWebhookEventJob;
use App\Modules\Payments\Models\WebhookEvent;
use App\Modules\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

/**
 * @param  array<string, mixed>  $payload
 */
function postSignedWebhook(
    array $payload,
    ?int $timestamp = null,
    ?string $signatureOverride = null,
    ?string $rawBodyOverride = null,
    string $provider = 'fake',
): TestResponse {
    $secret = (string) config('payments.webhook_secret');
    $ts = $timestamp ?? CarbonImmutable::now('UTC')->getTimestamp();
    $signedBody = json_encode($payload, JSON_THROW_ON_ERROR);
    $signature = $signatureOverride ?? FakeGateway::sign($signedBody, $ts, $secret);
    $sentBody = $rawBodyOverride ?? $signedBody;

    return test()->call(
        method: 'POST',
        uri: "/api/v1/webhooks/payments/{$provider}",
        parameters: [],
        cookies: [],
        files: [],
        server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_WEBHOOK_TIMESTAMP' => (string) $ts,
            'HTTP_X_WEBHOOK_SIGNATURE' => $signature,
        ],
        content: $sentBody,
    );
}

it('rejects bad signature, old timestamp, and tampered body with 401 problem+json', function (): void {
    Queue::fake();

    $payload = [
        'event_id' => 'evt_bad_1',
        'event_type' => 'payment.succeeded',
        'provider_payment_id' => 'fake_pay_missing',
        'amount_minor' => 5000,
        'currency' => 'USD',
    ];

    // Bad signature
    postSignedWebhook($payload, signatureOverride: 'deadbeef')
        ->assertUnauthorized()
        ->assertHeader('Content-Type', 'application/problem+json');

    // Old timestamp (301 seconds ago > 5 minute tolerance)
    postSignedWebhook($payload, timestamp: CarbonImmutable::now('UTC')->subSeconds(301)->getTimestamp())
        ->assertUnauthorized()
        ->assertHeader('Content-Type', 'application/problem+json');

    // Tampered body after signing
    $tamperedBody = json_encode([...$payload, 'amount_minor' => 1], JSON_THROW_ON_ERROR);
    postSignedWebhook($payload, rawBodyOverride: $tamperedBody)
        ->assertUnauthorized()
        ->assertHeader('Content-Type', 'application/problem+json');

    expect(WebhookEvent::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('stores valid webhook, dispatches queued job, handles duplicates idempotently, and recovers failed dispatches', function (): void {
    Queue::fake();

    $payload = [
        'event_id' => 'evt_ingest_1',
        'event_type' => 'payment.succeeded',
        'provider_payment_id' => 'fake_pay_abc',
        'amount_minor' => 5000,
        'currency' => 'USD',
    ];

    postSignedWebhook($payload)
        ->assertStatus(202)
        ->assertJsonPath('status', 'accepted');

    // Duplicate delivery returns 202 and does not dispatch again
    postSignedWebhook($payload)
        ->assertStatus(202)
        ->assertJsonPath('status', 'duplicate');

    expect(WebhookEvent::query()->count())->toBe(1);
    Queue::assertPushed(ProcessWebhookEventJob::class, 1);

    // Simulate an event whose initial dispatch failed: 4 minutes old is within the 5-minute grace window
    $stale = WebhookEvent::query()->firstOrFail();
    $stale->update(['received_at' => CarbonImmutable::now('UTC')->subMinutes(4)]);

    expect(app(RecoverUnprocessedWebhooks::class)->handle())->toBe(0);

    // At 5 minutes old it is picked up by the default recovery sweeper
    $stale->update(['received_at' => CarbonImmutable::now('UTC')->subMinutes(5)]);

    $recovered = app(RecoverUnprocessedWebhooks::class)->handle();
    expect($recovered)->toBe(1);
    Queue::assertPushed(ProcessWebhookEventJob::class, 2);

    // Permanently failed job marks webhook_events.status = failed with visible last_error
    $job = new ProcessWebhookEventJob($stale->id);
    $job->failed(new RuntimeException('Unknown payment reference'));

    expect($stale->refresh()->status)->toBe(WebhookEventStatus::Failed)
        ->and($stale->last_error)->toBe('Unknown payment reference');
});

it('settles a pending order to paid, moves held to sold, and ignores forged tenant or order ids in webhook body', function (): void {
    $tenantA = Tenant::factory()->create();
    $tenantB = Tenant::factory()->create();
    $event = Event::factory()->for($tenantA)->published()->create(['currency' => 'USD']);
    $ticketType = TicketType::factory()->for($tenantA)->for($event)->create([
        'base_price_minor' => 5000,
        'capacity' => 10,
    ]);

    $order = app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenantA->id,
        eventId: $event->id,
        customerEmail: 'buyer@example.com',
        lines: [new OrderLineInput($ticketType->id, 2)],
    ));
    $payment = app(StartPayment::class)->handle($tenantA->id, $order->id);

    postSignedWebhook([
        'event_id' => 'evt_pending_ok',
        'event_type' => 'payment.succeeded',
        'provider_payment_id' => $payment->provider_payment_id,
        'amount_minor' => 10000,
        'currency' => 'USD',
        // Forged fields that must never be trusted
        'tenant_id' => $tenantB->id,
        'order_id' => 999999,
    ])->assertStatus(202);

    expect($order->refresh()->status)->toBe(OrderStatus::Paid)
        ->and($order->paid_at)->not->toBeNull()
        ->and($payment->refresh()->status)->toBe(PaymentStatus::Succeeded)
        ->and($payment->paid_at)->not->toBeNull()
        ->and($ticketType->refresh()->held_quantity)->toBe(0)
        ->and($ticketType->sold_quantity)->toBe(2);
});

it('re-claims stock and marks an expired order paid when stock is still available', function (): void {
    $t0 = CarbonImmutable::now('UTC')->subMinutes(20);
    $tenant = Tenant::factory()->create();
    $event = Event::factory()->for($tenant)->published()->create(['currency' => 'USD']);
    $ticketType = TicketType::factory()->for($tenant)->for($event)->create([
        'base_price_minor' => 5000,
        'capacity' => 10,
    ]);

    $order = app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput($tenant->id, $event->id, 'late@example.com', [new OrderLineInput($ticketType->id, 3)], now: $t0));
    $payment = app(StartPayment::class)->handle($tenant->id, $order->id, $t0);

    app(ExpireOverdueOrders::class)->handle(now: CarbonImmutable::now('UTC'));
    expect($order->refresh()->status)->toBe(OrderStatus::Expired)
        ->and($ticketType->refresh()->held_quantity)->toBe(0);

    postSignedWebhook([
        'event_id' => 'evt_expired_reclaim',
        'event_type' => 'payment.succeeded',
        'provider_payment_id' => $payment->provider_payment_id,
        'amount_minor' => 15000,
        'currency' => 'USD',
    ])->assertStatus(202);

    expect($order->refresh()->status)->toBe(OrderStatus::Paid)
        ->and($payment->refresh()->status)->toBe(PaymentStatus::Succeeded)
        ->and($ticketType->refresh()->held_quantity)->toBe(0)
        ->and($ticketType->sold_quantity)->toBe(3);
});

it('moves an expired order to refund_required when no stock is left for a late payment', function (): void {
    $t0 = CarbonImmutable::now('UTC')->subMinutes(20);
    $tenant = Tenant::factory()->create();
    $event = Event::factory()->for($tenant)->published()->create(['currency' => 'USD']);
    $ticketType = TicketType::factory()->for($tenant)->for($event)->create([
        'base_price_minor' => 5000,
        'capacity' => 3,
    ]);

    $order = app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput($tenant->id, $event->id, 'late@example.com', [new OrderLineInput($ticketType->id, 3)], now: $t0));
    $payment = app(StartPayment::class)->handle($tenant->id, $order->id, $t0);

    app(ExpireOverdueOrders::class)->handle(now: CarbonImmutable::now('UTC'));

    // Another buyer takes 2 of the 3 tickets, leaving only 1
    app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput($tenant->id, $event->id, 'other@example.com', [new OrderLineInput($ticketType->id, 2)]));

    postSignedWebhook([
        'event_id' => 'evt_expired_no_stock',
        'event_type' => 'payment.succeeded',
        'provider_payment_id' => $payment->provider_payment_id,
        'amount_minor' => 15000,
        'currency' => 'USD',
    ])->assertStatus(202);

    expect($order->refresh()->status)->toBe(OrderStatus::RefundRequired)
        ->and($payment->refresh()->status)->toBe(PaymentStatus::RefundRequired)
        ->and($ticketType->refresh()->held_quantity)->toBe(2)
        ->and($ticketType->sold_quantity)->toBe(0);
});

it('moves a cancelled order to refund_required when a payment succeeds late', function (): void {
    $tenant = Tenant::factory()->create();
    $event = Event::factory()->for($tenant)->published()->create(['currency' => 'USD']);
    $ticketType = TicketType::factory()->for($tenant)->for($event)->create(['base_price_minor' => 5000, 'capacity' => 10]);

    $order = app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput($tenant->id, $event->id, 'c@example.com', [new OrderLineInput($ticketType->id, 2)]));
    $payment = app(StartPayment::class)->handle($tenant->id, $order->id);
    app(CancelOrder::class)->handle($tenant->id, $order->id);

    postSignedWebhook([
        'event_id' => 'evt_cancelled_refund',
        'event_type' => 'payment.succeeded',
        'provider_payment_id' => $payment->provider_payment_id,
        'amount_minor' => 10000,
        'currency' => 'USD',
    ])->assertStatus(202);

    expect($order->refresh()->status)->toBe(OrderStatus::RefundRequired)
        ->and($payment->refresh()->status)->toBe(PaymentStatus::RefundRequired)
        ->and($ticketType->refresh()->held_quantity)->toBe(0)
        ->and($ticketType->sold_quantity)->toBe(0);
});

it('keeps order paid and flags an extra payment for refund when already paid by another payment', function (): void {
    $tenant = Tenant::factory()->create();
    $event = Event::factory()->for($tenant)->published()->create(['currency' => 'USD']);
    $ticketType = TicketType::factory()->for($tenant)->for($event)->create(['base_price_minor' => 5000, 'capacity' => 10]);

    $order = app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput($tenant->id, $event->id, 'dup@example.com', [new OrderLineInput($ticketType->id, 2)]));
    $payment1 = app(StartPayment::class)->handle($tenant->id, $order->id);

    // First attempt fails so a second payment attempt can be started
    postSignedWebhook([
        'event_id' => 'evt_first_pay_fail',
        'event_type' => 'payment.failed',
        'provider_payment_id' => $payment1->provider_payment_id,
        'amount_minor' => 10000,
        'currency' => 'USD',
    ])->assertStatus(202);

    $payment2 = app(StartPayment::class)->handle($tenant->id, $order->id);

    // Payment 2 succeeds first, settling the order
    postSignedWebhook([
        'event_id' => 'evt_second_pay',
        'event_type' => 'payment.succeeded',
        'provider_payment_id' => $payment2->provider_payment_id,
        'amount_minor' => 10000,
        'currency' => 'USD',
    ])->assertStatus(202);

    // Payment 1 also later reports success -> order stays paid, payment 1 flagged for refund
    postSignedWebhook([
        'event_id' => 'evt_first_pay_late_ok',
        'event_type' => 'payment.succeeded',
        'provider_payment_id' => $payment1->provider_payment_id,
        'amount_minor' => 10000,
        'currency' => 'USD',
    ])->assertStatus(202);

    expect($order->refresh()->status)->toBe(OrderStatus::Paid)
        ->and($payment2->refresh()->status)->toBe(PaymentStatus::Succeeded)
        ->and($payment1->refresh()->status)->toBe(PaymentStatus::RefundRequired)
        ->and($ticketType->refresh()->held_quantity)->toBe(0)
        ->and($ticketType->sold_quantity)->toBe(2);
});

it('flags payment for review and leaves order pending when amount or currency does not match', function (
    int $webhookAmount,
    string $webhookCurrency,
): void {
    $tenant = Tenant::factory()->create();
    $event = Event::factory()->for($tenant)->published()->create(['currency' => 'USD']);
    $ticketType = TicketType::factory()->for($tenant)->for($event)->create(['base_price_minor' => 5000, 'capacity' => 10]);

    $order = app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput($tenant->id, $event->id, 'mismatch@example.com', [new OrderLineInput($ticketType->id, 2)]));
    $payment = app(StartPayment::class)->handle($tenant->id, $order->id);

    postSignedWebhook([
        'event_id' => "evt_mismatch_{$webhookAmount}_{$webhookCurrency}",
        'event_type' => 'payment.succeeded',
        'provider_payment_id' => $payment->provider_payment_id,
        'amount_minor' => $webhookAmount,
        'currency' => $webhookCurrency,
    ])->assertStatus(202);

    expect($order->refresh()->status)->toBe(OrderStatus::Pending)
        ->and($payment->refresh()->status)->toBe(PaymentStatus::ReviewRequired)
        ->and($ticketType->refresh()->held_quantity)->toBe(2)
        ->and($ticketType->sold_quantity)->toBe(0);
})->with([
    'wrong amount' => [9999, 'USD'],
    'wrong currency' => [10000, 'EUR'],
]);

it('leaves order pending when a payment fails', function (): void {
    $tenant = Tenant::factory()->create();
    $event = Event::factory()->for($tenant)->published()->create(['currency' => 'USD']);
    $ticketType = TicketType::factory()->for($tenant)->for($event)->create(['base_price_minor' => 5000, 'capacity' => 10]);

    $order = app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput($tenant->id, $event->id, 'fail@example.com', [new OrderLineInput($ticketType->id, 2)]));
    $payment = app(StartPayment::class)->handle($tenant->id, $order->id);

    postSignedWebhook([
        'event_id' => 'evt_failed_1',
        'event_type' => 'payment.failed',
        'provider_payment_id' => $payment->provider_payment_id,
        'amount_minor' => 10000,
        'currency' => 'USD',
    ])->assertStatus(202);

    expect($order->refresh()->status)->toBe(OrderStatus::Pending)
        ->and($payment->refresh()->status)->toBe(PaymentStatus::Failed)
        ->and($ticketType->refresh()->held_quantity)->toBe(2)
        ->and($ticketType->sold_quantity)->toBe(0);

    // Re-running ProcessWebhookEvent on an already processed event is a no-op
    $eventRow = WebhookEvent::query()->where('event_id', 'evt_failed_1')->firstOrFail();
    $attemptsBefore = $eventRow->attempts;
    app(ProcessWebhookEvent::class)->handle($eventRow->id);
    expect($eventRow->refresh()->attempts)->toBe($attemptsBefore);
});

it('rejects all webhooks when webhook_secret is missing from configuration', function (): void {
    Queue::fake();

    config(['payments.webhook_secret' => null]);
    app()->forgetInstance(PaymentGateway::class);

    $payload = [
        'event_id' => 'evt_no_secret',
        'event_type' => 'payment.succeeded',
        'provider_payment_id' => 'fake_pay_x',
        'amount_minor' => 5000,
        'currency' => 'USD',
    ];

    $ts = CarbonImmutable::now('UTC')->getTimestamp();
    $rawBody = json_encode($payload, JSON_THROW_ON_ERROR);
    $sigWithEmpty = FakeGateway::sign($rawBody, $ts, '');

    postSignedWebhook($payload, timestamp: $ts, signatureOverride: $sigWithEmpty)
        ->assertUnauthorized()
        ->assertHeader('Content-Type', 'application/problem+json');

    expect(WebhookEvent::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('handles payment.succeeded even when the payment was previously marked failed', function (): void {
    $tenant = Tenant::factory()->create();
    $event = Event::factory()->for($tenant)->published()->create(['currency' => 'USD']);
    $ticketType = TicketType::factory()->for($tenant)->for($event)->create(['base_price_minor' => 5000, 'capacity' => 10]);

    $order = app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput($tenant->id, $event->id, 'recover@example.com', [new OrderLineInput($ticketType->id, 2)]));
    $payment = app(StartPayment::class)->handle($tenant->id, $order->id);

    postSignedWebhook([
        'event_id' => 'evt_fail_first',
        'event_type' => 'payment.failed',
        'provider_payment_id' => $payment->provider_payment_id,
        'amount_minor' => 10000,
        'currency' => 'USD',
    ])->assertStatus(202);

    expect($payment->refresh()->status)->toBe(PaymentStatus::Failed)
        ->and($order->refresh()->status)->toBe(OrderStatus::Pending);

    // Later, provider sends payment.succeeded for the same payment -> must settle!
    postSignedWebhook([
        'event_id' => 'evt_succeed_after_fail',
        'event_type' => 'payment.succeeded',
        'provider_payment_id' => $payment->provider_payment_id,
        'amount_minor' => 10000,
        'currency' => 'USD',
    ])->assertStatus(202);

    expect($payment->refresh()->status)->toBe(PaymentStatus::Succeeded)
        ->and($payment->paid_at)->not->toBeNull()
        ->and($order->refresh()->status)->toBe(OrderStatus::Paid)
        ->and($ticketType->refresh()->held_quantity)->toBe(0)
        ->and($ticketType->sold_quantity)->toBe(2);
});
