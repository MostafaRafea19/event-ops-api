<?php

declare(strict_types=1);

use App\Modules\Integration\Actions\RelayOutboxBatch;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

DB::selectOne('SELECT 1');
$driver = DB::connection()->getDriverName();

/** @var array<string, mixed> $payload */
$payload = json_decode((string) ($argv[1] ?? '{}'), true, 512, JSON_THROW_ON_ERROR);

$readyAt = microtime(true);
$late = $readyAt > (float) $payload['start_at'];

$sleepMicros = (int) (((float) $payload['start_at'] - $readyAt) * 1_000_000);
if ($sleepMicros > 0) {
    usleep($sleepMicros);
}

try {
    $relay = $app->make(RelayOutboxBatch::class);
    $claimed = $relay->claimBatch(
        batchSize: (int) $payload['batch_size'],
        workerId: (string) $payload['worker_id'],
        leaseSeconds: (int) $payload['lease_seconds'],
        now: CarbonImmutable::parse((string) $payload['now']),
    );

    echo json_encode([
        'status' => 'ok',
        'driver' => $driver,
        'late' => $late,
        'claimed_ids' => $claimed->pluck('id')->map(static fn (mixed $id): int => (int) $id)->values()->all(),
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    echo json_encode([
        'status' => 'error',
        'driver' => $driver,
        'late' => $late,
        'exception' => $e::class,
        'message' => $e->getMessage(),
    ], JSON_THROW_ON_ERROR);
}
