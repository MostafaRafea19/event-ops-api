<?php

declare(strict_types=1);

use App\Modules\Catalog\Models\Event;
use App\Modules\Catalog\Models\TicketType;
use App\Modules\Integration\Models\OutboxMessage;
use App\Modules\Ordering\Actions\PlaceOrderHold;
use App\Modules\Ordering\DTOs\OrderLineInput;
use App\Modules\Ordering\DTOs\PlaceOrderHoldInput;
use App\Modules\Ordering\Enums\OrderStatus;
use App\Modules\Ordering\Models\Order;
use App\Modules\Ordering\Models\OrderItem;
use App\Modules\Payments\Actions\StartPayment;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Enums\WebhookEventStatus;
use App\Modules\Payments\Gateways\FakeGateway;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\WebhookEvent;
use App\Modules\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    Artisan::call('migrate', ['--force' => true]);
    $this->createdTenantIds = [];
    $this->createdWebhookEventIds = [];
});

afterEach(function (): void {
    if ($this->createdWebhookEventIds !== []) {
        WebhookEvent::query()->whereIn('event_id', $this->createdWebhookEventIds)->delete();
    }

    foreach ($this->createdTenantIds as $tenantId) {
        OutboxMessage::query()->where('tenant_id', $tenantId)->delete();
        Payment::query()->where('tenant_id', $tenantId)->delete();
        OrderItem::query()->where('tenant_id', $tenantId)->delete();
        Order::query()->where('tenant_id', $tenantId)->delete();
        Tenant::query()->whereKey($tenantId)->delete();
    }
});

/**
 * @param  list<array<string, mixed>>  $payloads
 * @return list<array<string, mixed>>
 */
function runParallelPaymentWorkers(array $payloads): array
{
    $workerScript = base_path('tests/Concurrency/run_payment_worker.php');
    $expectedDriver = DB::connection()->getDriverName();
    $startAt = microtime(true) + 1.5;

    /** @var list<Process> $processes */
    $processes = [];

    foreach ($payloads as $payload) {
        $payload['start_at'] = $startAt;
        $process = new Process([
            PHP_BINARY,
            $workerScript,
            json_encode($payload, JSON_THROW_ON_ERROR),
        ], base_path());
        $process->setTimeout(30);
        $process->start();
        $processes[] = $process;
    }

    $results = [];
    foreach ($processes as $index => $process) {
        $process->wait();
        $stdout = trim($process->getOutput());
        $stderr = trim($process->getErrorOutput());

        if ($stdout === '') {
            test()->fail("Payment worker #{$index} produced empty stdout. Exit={$process->getExitCode()}, stderr={$stderr}");
        }

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);

        if (($decoded['late'] ?? true) === true) {
            test()->fail("Payment worker #{$index} was ready after the start_at barrier.");
        }

        expect($decoded['driver'] ?? null)->toBe($expectedDriver);
        $results[] = $decoded;
    }

    return $results;
}

it('processes the same webhook event delivered five times simultaneously exactly once', function (): void {
    $tenant = Tenant::factory()->create();
    $this->createdTenantIds[] = $tenant->id;

    $event = Event::factory()->for($tenant)->published()->create(['currency' => 'USD']);
    $ticketType = TicketType::factory()->for($tenant)->for($event)->create([
        'base_price_minor' => 5000,
        'capacity' => 10,
    ]);

    $order = app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenant->id,
        eventId: $event->id,
        customerEmail: 'race-webhook@example.com',
        lines: [new OrderLineInput($ticketType->id, 3)],
    ));
    $payment = app(StartPayment::class)->handle($tenant->id, $order->id);

    $eventId = 'evt_concurrent_'.bin2hex(random_bytes(6));
    $this->createdWebhookEventIds[] = $eventId;

    $rawBody = json_encode([
        'event_id' => $eventId,
        'event_type' => 'payment.succeeded',
        'provider_payment_id' => $payment->provider_payment_id,
        'amount_minor' => 15000,
        'currency' => 'USD',
    ], JSON_THROW_ON_ERROR);

    $timestamp = CarbonImmutable::now('UTC')->getTimestamp();
    $signature = FakeGateway::sign($rawBody, $timestamp, (string) config('payments.webhook_secret'));

    $payloads = [];
    for ($i = 1; $i <= 5; $i++) {
        $payloads[] = [
            'mode' => 'ingest_and_process',
            'provider' => 'fake',
            'raw_body' => $rawBody,
            'signature' => $signature,
            'timestamp' => (string) $timestamp,
        ];
    }

    $results = runParallelPaymentWorkers($payloads);

    $okResults = array_values(array_filter($results, static fn (array $r): bool => $r['status'] === 'ok'));
    $accepted = array_values(array_filter($okResults, static fn (array $r): bool => ($r['ingest_status'] ?? null) === 'accepted'));
    $duplicates = array_values(array_filter($okResults, static fn (array $r): bool => ($r['ingest_status'] ?? null) === 'duplicate'));

    expect($okResults)->toHaveCount(5)
        ->and($accepted)->toHaveCount(1)
        ->and($duplicates)->toHaveCount(4)
        ->and(WebhookEvent::query()->where('event_id', $eventId)->count())->toBe(1)
        ->and(WebhookEvent::query()->where('event_id', $eventId)->firstOrFail()->status)->toBe(WebhookEventStatus::Processed)
        ->and($order->refresh()->status)->toBe(OrderStatus::Paid)
        ->and($payment->refresh()->status)->toBe(PaymentStatus::Succeeded)
        ->and($ticketType->refresh()->held_quantity)->toBe(0)
        ->and($ticketType->sold_quantity)->toBe(3);
});

it('keeps stock and order state consistent when payment webhook and expiry race on the same overdue order', function (): void {
    $t0 = CarbonImmutable::now('UTC')->subMinutes(20);
    $tenant = Tenant::factory()->create();
    $this->createdTenantIds[] = $tenant->id;

    $event = Event::factory()->for($tenant)->published()->create(['currency' => 'USD']);
    $ticketType = TicketType::factory()->for($tenant)->for($event)->create([
        'base_price_minor' => 5000,
        'capacity' => 10,
    ]);

    $order = app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenant->id,
        eventId: $event->id,
        customerEmail: 'race-pay-expire@example.com',
        lines: [new OrderLineInput($ticketType->id, 4)],
        now: $t0,
    ));
    $payment = app(StartPayment::class)->handle($tenant->id, $order->id, $t0);

    $eventId = 'evt_race_expire_'.bin2hex(random_bytes(6));
    $this->createdWebhookEventIds[] = $eventId;

    $webhookEvent = WebhookEvent::query()->create([
        'provider' => 'fake',
        'event_id' => $eventId,
        'event_type' => 'payment.succeeded',
        'raw_body' => json_encode([
            'event_id' => $eventId,
            'event_type' => 'payment.succeeded',
            'provider_payment_id' => $payment->provider_payment_id,
            'amount_minor' => 20000,
            'currency' => 'USD',
        ], JSON_THROW_ON_ERROR),
        'status' => WebhookEventStatus::Received,
        'attempts' => 0,
        'received_at' => CarbonImmutable::now('UTC'),
    ]);

    $results = runParallelPaymentWorkers([
        ['mode' => 'process_event', 'webhook_event_id' => $webhookEvent->id],
        ['mode' => 'expire', 'now' => CarbonImmutable::now('UTC')->toIso8601String()],
    ]);

    expect($results[0]['status'])->toBe('ok')
        ->and($results[1]['status'])->toBe('ok')
        ->and($webhookEvent->refresh()->status)->toBe(WebhookEventStatus::Processed)
        ->and($order->refresh()->status)->toBe(OrderStatus::Paid)
        ->and($payment->refresh()->status)->toBe(PaymentStatus::Succeeded)
        ->and($ticketType->refresh()->held_quantity)->toBe(0)
        ->and($ticketType->sold_quantity)->toBe(4);
});
