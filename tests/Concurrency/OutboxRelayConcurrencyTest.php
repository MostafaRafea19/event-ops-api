<?php

declare(strict_types=1);

use App\Modules\Integration\Enums\OutboxStatus;
use App\Modules\Integration\Models\OutboxMessage;
use App\Modules\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    Artisan::call('migrate', ['--force' => true]);
});

it('prevents two parallel relays from claiming the same outbox row via FOR UPDATE SKIP LOCKED', function (): void {
    $tenant = Tenant::factory()->create();
    $now = CarbonImmutable::parse('2026-07-01 12:00:00', 'UTC');
    $createdIds = [];

    for ($i = 1; $i <= 10; $i++) {
        $messageId = Str::uuid()->toString();
        /** @var OutboxMessage $row */
        $row = OutboxMessage::query()->create([
            'message_id' => $messageId,
            'tenant_id' => $tenant->id,
            'aggregate_type' => 'order',
            'aggregate_id' => $i,
            'event_type' => 'order.paid',
            'schema_version' => 1,
            'routing_key' => 'order.paid.v1',
            'payload' => ['message_id' => $messageId, 'seq' => $i],
            'status' => OutboxStatus::Pending,
            'attempts' => 0,
        ]);
        $createdIds[] = $row->id;
    }

    try {
        $startAt = microtime(true) + 1.5;
        $workerScript = base_path('tests/Concurrency/run_outbox_worker.php');

        $processes = [];
        for ($w = 1; $w <= 2; $w++) {
            $payload = json_encode([
                'start_at' => $startAt,
                'batch_size' => 5,
                'worker_id' => "relay-worker-{$w}",
                'lease_seconds' => 30,
                'now' => $now->toIso8601String(),
            ], JSON_THROW_ON_ERROR);

            $process = new Process([PHP_BINARY, $workerScript, $payload], base_path());
            $process->setTimeout(30);
            $process->start();
            $processes[] = $process;
        }

        $results = [];
        foreach ($processes as $process) {
            $process->wait();
            expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
            /** @var array{status: string, late: bool, claimed_ids: list<int>} $decoded */
            $decoded = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
            expect($decoded['status'])->toBe('ok')
                ->and($decoded['late'])->toBeFalse();
            $results[] = $decoded;
        }

        $worker1Ids = $results[0]['claimed_ids'];
        $worker2Ids = $results[1]['claimed_ids'];

        $overlap = array_values(array_intersect($worker1Ids, $worker2Ids));
        $union = array_values(array_unique(array_merge($worker1Ids, $worker2Ids)));
        sort($union);
        sort($createdIds);

        expect($overlap)->toBe([])
            ->and($union)->toBe($createdIds);
    } finally {
        OutboxMessage::query()->whereIn('id', $createdIds)->delete();
        $tenant->delete();
    }
});
