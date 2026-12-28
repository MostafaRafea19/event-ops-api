<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Catalog\Models\Event;
use App\Modules\Catalog\Models\TicketType;
use App\Modules\Ordering\Actions\PlaceOrderHold;
use App\Modules\Ordering\DTOs\OrderLineInput;
use App\Modules\Ordering\DTOs\PlaceOrderHoldInput;
use App\Modules\Ordering\Enums\OrderStatus;
use App\Modules\Ordering\Exceptions\InsufficientStockException;
use App\Modules\Ordering\Exceptions\InvalidOrderTransitionException;
use App\Modules\Ordering\Models\IdempotencyKey;
use App\Modules\Ordering\Models\Order;
use App\Modules\Ordering\Models\OrderItem;
use App\Modules\Tenancy\Actions\CreatePartnerToken;
use App\Modules\Tenancy\Enums\TenantRole;
use App\Modules\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    Artisan::call('migrate', ['--force' => true]);
    $this->createdTenantIds = [];
    $this->createdUserIds = [];
});

afterEach(function (): void {
    foreach ($this->createdTenantIds as $tenantId) {
        IdempotencyKey::query()->where('tenant_id', $tenantId)->delete();
        OrderItem::query()->where('tenant_id', $tenantId)->delete();
        Order::query()->where('tenant_id', $tenantId)->delete();
        Tenant::query()->whereKey($tenantId)->delete();
    }

    foreach ($this->createdUserIds as $userId) {
        User::query()->whereKey($userId)->delete();
    }
});

/**
 * @param  list<array<string, mixed>>  $payloads
 * @return list<array<string, mixed>>
 */
function runParallelOrderingWorkers(array $payloads): array
{
    $workerScript = base_path('tests/Concurrency/run_ordering_worker.php');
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
            test()->fail("Ordering worker #{$index} produced empty stdout. Exit={$process->getExitCode()}, stderr={$stderr}");
        }

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);

        if (($decoded['late'] ?? true) === true) {
            test()->fail("Ordering worker #{$index} was ready after the start_at barrier.");
        }

        expect($decoded['driver'] ?? null)->toBe($expectedDriver);
        $results[] = $decoded;
    }

    return $results;
}

it('releases stock exactly once when two expiry workers run in parallel', function (): void {
    $t0 = CarbonImmutable::now('UTC')->subMinutes(20);
    $tenant = Tenant::factory()->create();
    $this->createdTenantIds[] = $tenant->id;

    $event = Event::factory()->for($tenant)->published()->create();
    $ticketType = TicketType::factory()->for($tenant)->for($event)->create([
        'capacity' => 30,
        'held_quantity' => 0,
        'sold_quantity' => 0,
    ]);

    $hold = app(PlaceOrderHold::class);
    for ($i = 1; $i <= 5; $i++) {
        $hold->handle(new PlaceOrderHoldInput(
            tenantId: $tenant->id,
            eventId: $event->id,
            customerEmail: "overdue{$i}@example.com",
            lines: [new OrderLineInput($ticketType->id, 2)],
            now: $t0,
        ));
    }

    expect($ticketType->refresh()->held_quantity)->toBe(10);

    $cutoff = CarbonImmutable::now('UTC')->toIso8601String();
    $results = runParallelOrderingWorkers([
        ['mode' => 'expire', 'now' => $cutoff, 'batch_size' => 2],
        ['mode' => 'expire', 'now' => $cutoff, 'batch_size' => 2],
    ]);

    $totalExpired = array_sum(array_map(
        static fn (array $r): int => (int) ($r['expired_count'] ?? 0),
        $results,
    ));

    expect($results[0]['status'])->toBe('ok')
        ->and($results[1]['status'])->toBe('ok')
        ->and($totalExpired)->toBe(5)
        ->and($ticketType->refresh()->held_quantity)->toBe(0)
        ->and(Order::query()->where('tenant_id', $tenant->id)->where('status', OrderStatus::Expired->value)->count())->toBe(5);
});

it('releases stock exactly once when expiry and admin cancel race on the same overdue order', function (): void {
    $t0 = CarbonImmutable::now('UTC')->subMinutes(20);
    $tenant = Tenant::factory()->create();
    $this->createdTenantIds[] = $tenant->id;

    $event = Event::factory()->for($tenant)->published()->create();
    $ticketType = TicketType::factory()->for($tenant)->for($event)->create([
        'capacity' => 10,
        'held_quantity' => 0,
        'sold_quantity' => 0,
    ]);

    $order = app(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: $tenant->id,
        eventId: $event->id,
        customerEmail: 'race@example.com',
        lines: [new OrderLineInput($ticketType->id, 4)],
        now: $t0,
    ));

    expect($ticketType->refresh()->held_quantity)->toBe(4);

    $nowIso = CarbonImmutable::now('UTC')->toIso8601String();
    $results = runParallelOrderingWorkers([
        ['mode' => 'expire', 'now' => $nowIso, 'batch_size' => 10],
        ['mode' => 'cancel', 'tenant_id' => $tenant->id, 'order_id' => $order->id, 'now' => $nowIso],
    ]);

    $expireResult = $results[0];
    $cancelResult = $results[1];

    $expireWon = $expireResult['status'] === 'ok' && ($expireResult['expired_count'] ?? 0) === 1;
    $cancelWon = $cancelResult['status'] === 'ok' && ($cancelResult['order_status'] ?? null) === OrderStatus::Cancelled->value;

    // Exactly one of expire or cancel must win
    expect($expireWon xor $cancelWon)->toBeTrue();

    if ($expireWon) {
        expect($cancelResult['exception'] ?? null)->toBe(InvalidOrderTransitionException::class)
            ->and($order->refresh()->status)->toBe(OrderStatus::Expired);
    } else {
        expect($expireResult['expired_count'] ?? null)->toBe(0)
            ->and($order->refresh()->status)->toBe(OrderStatus::Cancelled);
    }

    expect($ticketType->refresh()->held_quantity)->toBe(0);
});

it('creates one order and returns identical responses for five simultaneous requests with the same Idempotency-Key', function (): void {
    $tenant = Tenant::factory()->create();
    $this->createdTenantIds[] = $tenant->id;

    $owner = User::factory()->create();
    $this->createdUserIds[] = $owner->id;
    $tenant->users()->attach($owner->id, ['role' => TenantRole::Owner->value]);

    $newToken = (new CreatePartnerToken)->handle($owner, $tenant, 'concurrent-partner', ['orders:write', 'orders:read']);
    $tokenId = (int) $newToken->accessToken->getKey();

    $event = Event::factory()->for($tenant)->published()->create();
    $ticketType = TicketType::factory()->for($tenant)->for($event)->create([
        'base_price_minor' => 5000,
        'capacity' => 20,
        'held_quantity' => 0,
        'sold_quantity' => 0,
    ]);

    $payloads = [];
    for ($i = 1; $i <= 5; $i++) {
        $payloads[] = [
            'mode' => 'idempotent_order',
            'tenant_id' => $tenant->id,
            'token_id' => $tokenId,
            'idempotency_key' => 'simultaneous-key-123',
            'event_id' => $event->id,
            'customer_email' => 'same@example.com',
            'lines' => [
                ['ticket_type_id' => $ticketType->id, 'quantity' => 3],
            ],
        ];
    }

    $results = runParallelOrderingWorkers($payloads);

    $okResults = array_values(array_filter($results, static fn (array $r): bool => $r['status'] === 'ok'));
    expect($okResults)->toHaveCount(5);

    $firstBody = $okResults[0]['response_body'];
    foreach ($okResults as $result) {
        expect($result['http_status'])->toBe(201)
            ->and($result['response_body'])->toEqual($firstBody);
    }

    $freshCount = count(array_filter($okResults, static fn (array $r): bool => ($r['replayed'] ?? true) === false));
    $replayedCount = count(array_filter($okResults, static fn (array $r): bool => ($r['replayed'] ?? false) === true));

    expect($freshCount)->toBe(1)
        ->and($replayedCount)->toBe(4)
        ->and($ticketType->refresh()->held_quantity)->toBe(3)
        ->and(Order::query()->where('tenant_id', $tenant->id)->count())->toBe(1)
        ->and(IdempotencyKey::query()->where('tenant_id', $tenant->id)->count())->toBe(1);
});

it('returns InsufficientStockException to all five simultaneous same-key requests when stock is insufficient and leaves no order or key', function (): void {
    $tenant = Tenant::factory()->create();
    $this->createdTenantIds[] = $tenant->id;

    $owner = User::factory()->create();
    $this->createdUserIds[] = $owner->id;
    $tenant->users()->attach($owner->id, ['role' => TenantRole::Owner->value]);

    $newToken = (new CreatePartnerToken)->handle($owner, $tenant, 'concurrent-partner-fail', ['orders:write', 'orders:read']);
    $tokenId = (int) $newToken->accessToken->getKey();

    $event = Event::factory()->for($tenant)->published()->create();
    $ticketType = TicketType::factory()->for($tenant)->for($event)->create([
        'base_price_minor' => 5000,
        'capacity' => 1, // only 1 available, requests ask for 2
        'held_quantity' => 0,
        'sold_quantity' => 0,
    ]);

    $payloads = [];
    for ($i = 1; $i <= 5; $i++) {
        $payloads[] = [
            'mode' => 'idempotent_order',
            'tenant_id' => $tenant->id,
            'token_id' => $tokenId,
            'idempotency_key' => 'simultaneous-fail-key-456',
            'event_id' => $event->id,
            'customer_email' => 'fail@example.com',
            'lines' => [
                ['ticket_type_id' => $ticketType->id, 'quantity' => 2],
            ],
        ];
    }

    $results = runParallelOrderingWorkers($payloads);

    $stockFailures = array_values(array_filter(
        $results,
        static fn (array $r): bool => ($r['status'] ?? null) === 'error'
            && ($r['exception'] ?? null) === InsufficientStockException::class,
    ));

    expect($stockFailures)->toHaveCount(5)
        ->and($ticketType->refresh()->held_quantity)->toBe(0)
        ->and(Order::query()->where('tenant_id', $tenant->id)->count())->toBe(0)
        ->and(IdempotencyKey::query()->where('tenant_id', $tenant->id)->count())->toBe(0);
});
