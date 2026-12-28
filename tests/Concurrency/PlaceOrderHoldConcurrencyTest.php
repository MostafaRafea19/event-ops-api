<?php

declare(strict_types=1);

use App\Modules\Catalog\Models\Event;
use App\Modules\Catalog\Models\TicketType;
use App\Modules\Ordering\Exceptions\InsufficientStockException;
use App\Modules\Ordering\Models\Order;
use App\Modules\Ordering\Models\OrderItem;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    Artisan::call('migrate', ['--force' => true]);
    $this->createdTenantIds = [];
});

afterEach(function (): void {
    foreach ($this->createdTenantIds as $tenantId) {
        OrderItem::query()->where('tenant_id', $tenantId)->delete();
        Order::query()->where('tenant_id', $tenantId)->delete();
        Tenant::query()->whereKey($tenantId)->delete();
    }
});

/**
 * @param  list<array<string, mixed>>  $payloads
 * @return list<array{status: string, driver: string, late: bool, order_id?: int, exception?: string, message?: string}>
 */
function runParallelHoldWorkers(array $payloads): array
{
    $workerScript = base_path('tests/Concurrency/run_hold_worker.php');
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
            test()->fail("Concurrency worker #{$index} produced empty stdout. Exit={$process->getExitCode()}, stderr={$stderr}");
        }

        /** @var array{status: string, driver: string, late: bool, order_id?: int, exception?: string, message?: string} $decoded */
        $decoded = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);

        if ($decoded['late'] === true) {
            test()->fail("Concurrency worker #{$index} was ready after the start_at barrier; increase barrier lead time.");
        }

        expect($decoded['driver'])->toBe($expectedDriver);
        $results[] = $decoded;
    }

    return $results;
}

it('allows exactly one winner when parallel processes compete for the last ticket', function (): void {
    $tenant = Tenant::factory()->create();
    $this->createdTenantIds[] = $tenant->id;

    $event = Event::factory()->for($tenant)->published()->create();
    $ticketType = TicketType::factory()->for($tenant)->for($event)->create([
        'capacity' => 5,
        'held_quantity' => 2,
        'sold_quantity' => 2, // exactly 1 ticket remaining
    ]);

    $payloads = [];
    for ($i = 1; $i <= 5; $i++) {
        $payloads[] = [
            'tenant_id' => $tenant->id,
            'event_id' => $event->id,
            'customer_email' => "racer{$i}@example.com",
            'lines' => [
                ['ticket_type_id' => $ticketType->id, 'quantity' => 1],
            ],
        ];
    }

    $results = runParallelHoldWorkers($payloads);

    $winners = array_values(array_filter($results, static fn (array $r): bool => $r['status'] === 'ok'));
    $stockFailures = array_values(array_filter(
        $results,
        static fn (array $r): bool => ($r['exception'] ?? null) === InsufficientStockException::class,
    ));

    expect($winners)->toHaveCount(1)
        ->and($stockFailures)->toHaveCount(4)
        ->and($ticketType->refresh()->held_quantity)->toBe(3)
        ->and($ticketType->availableQuantity())->toBe(0)
        ->and(Order::query()->where('tenant_id', $tenant->id)->count())->toBe(1);
});

it('completes two parallel orders for the same two ticket types in opposite order across 15 rounds without deadlocking', function (): void {
    $rounds = 15;

    $tenant = Tenant::factory()->create();
    $this->createdTenantIds[] = $tenant->id;

    $event = Event::factory()->for($tenant)->published()->create();
    $ticketA = TicketType::factory()->for($tenant)->for($event)->create([
        'name' => 'Ticket A',
        'capacity' => 100,
        'held_quantity' => 0,
        'sold_quantity' => 0,
    ]);
    $ticketB = TicketType::factory()->for($tenant)->for($event)->create([
        'name' => 'Ticket B',
        'capacity' => 100,
        'held_quantity' => 0,
        'sold_quantity' => 0,
    ]);

    for ($round = 1; $round <= $rounds; $round++) {
        $results = runParallelHoldWorkers([
            [
                'tenant_id' => $tenant->id,
                'event_id' => $event->id,
                'customer_email' => "order-ab-{$round}@example.com",
                'lines' => [
                    ['ticket_type_id' => $ticketA->id, 'quantity' => 2],
                    ['ticket_type_id' => $ticketB->id, 'quantity' => 3],
                ],
            ],
            [
                'tenant_id' => $tenant->id,
                'event_id' => $event->id,
                'customer_email' => "order-ba-{$round}@example.com",
                'lines' => [
                    ['ticket_type_id' => $ticketB->id, 'quantity' => 1],
                    ['ticket_type_id' => $ticketA->id, 'quantity' => 4],
                ],
            ],
        ]);

        $winners = array_values(array_filter($results, static fn (array $r): bool => $r['status'] === 'ok'));
        expect($winners)->toHaveCount(2);
    }

    expect($ticketA->refresh()->held_quantity)->toBe(6 * $rounds)
        ->and($ticketB->refresh()->held_quantity)->toBe(4 * $rounds)
        ->and(Order::query()->where('tenant_id', $tenant->id)->count())->toBe(2 * $rounds);
});
