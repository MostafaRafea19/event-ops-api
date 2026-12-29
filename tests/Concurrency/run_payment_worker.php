<?php

declare(strict_types=1);

use App\Modules\Ordering\Actions\ExpireOverdueOrders;
use App\Modules\Payments\Actions\IngestWebhook;
use App\Modules\Payments\Actions\ProcessWebhookEvent;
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
    $mode = (string) $payload['mode'];

    if ($mode === 'ingest_and_process') {
        $result = $app->make(IngestWebhook::class)->handle(
            provider: (string) $payload['provider'],
            rawBody: (string) $payload['raw_body'],
            signatureHeader: (string) $payload['signature'],
            timestampHeader: (string) $payload['timestamp'],
        );

        echo json_encode([
            'status' => 'ok',
            'driver' => $driver,
            'late' => $late,
            'ingest_status' => $result['status'],
            'webhook_event_id' => $result['webhook_event_id'],
        ], JSON_THROW_ON_ERROR);
    } elseif ($mode === 'process_event') {
        $app->make(ProcessWebhookEvent::class)->handle((int) $payload['webhook_event_id']);

        echo json_encode([
            'status' => 'ok',
            'driver' => $driver,
            'late' => $late,
        ], JSON_THROW_ON_ERROR);
    } elseif ($mode === 'expire') {
        $expired = $app->make(ExpireOverdueOrders::class)->handle(
            now: CarbonImmutable::parse((string) $payload['now']),
            batchSize: 50,
        );

        echo json_encode([
            'status' => 'ok',
            'driver' => $driver,
            'late' => $late,
            'expired_count' => $expired,
        ], JSON_THROW_ON_ERROR);
    } else {
        throw new InvalidArgumentException("Unknown worker mode: {$mode}");
    }
} catch (Throwable $e) {
    echo json_encode([
        'status' => 'error',
        'driver' => $driver,
        'late' => $late,
        'exception' => $e::class,
        'message' => $e->getMessage(),
    ], JSON_THROW_ON_ERROR);
}
