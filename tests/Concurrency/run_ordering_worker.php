<?php

declare(strict_types=1);

use App\Modules\Ordering\Actions\CancelOrder;
use App\Modules\Ordering\Actions\ExpireOverdueOrders;
use App\Modules\Ordering\Actions\PlaceIdempotentOrder;
use App\Modules\Ordering\DTOs\OrderLineInput;
use App\Modules\Ordering\DTOs\PlaceOrderHoldInput;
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

    if ($mode === 'expire') {
        $expired = $app->make(ExpireOverdueOrders::class)->handle(
            now: CarbonImmutable::parse((string) $payload['now']),
            batchSize: (int) ($payload['batch_size'] ?? 100),
        );

        echo json_encode([
            'status' => 'ok',
            'driver' => $driver,
            'late' => $late,
            'expired_count' => $expired,
        ], JSON_THROW_ON_ERROR);
    } elseif ($mode === 'cancel') {
        $order = $app->make(CancelOrder::class)->handle(
            tenantId: (int) $payload['tenant_id'],
            orderId: (int) $payload['order_id'],
            now: CarbonImmutable::parse((string) $payload['now']),
        );

        echo json_encode([
            'status' => 'ok',
            'driver' => $driver,
            'late' => $late,
            'order_status' => $order->status->value,
        ], JSON_THROW_ON_ERROR);
    } elseif ($mode === 'idempotent_order') {
        /** @var list<array{ticket_type_id: int, quantity: int}> $rawLines */
        $rawLines = $payload['lines'];
        $lines = array_map(
            static fn (array $line): OrderLineInput => new OrderLineInput(
                ticketTypeId: (int) $line['ticket_type_id'],
                quantity: (int) $line['quantity'],
            ),
            $rawLines,
        );

        $result = $app->make(PlaceIdempotentOrder::class)->handle(
            tenantId: (int) $payload['tenant_id'],
            tokenId: (int) $payload['token_id'],
            idempotencyKey: (string) $payload['idempotency_key'],
            input: new PlaceOrderHoldInput(
                tenantId: (int) $payload['tenant_id'],
                eventId: (int) $payload['event_id'],
                customerEmail: (string) $payload['customer_email'],
                lines: $lines,
            ),
        );

        echo json_encode([
            'status' => 'ok',
            'driver' => $driver,
            'late' => $late,
            'http_status' => $result->statusCode,
            'replayed' => $result->replayed,
            'response_body' => $result->responseBody,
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
