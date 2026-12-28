<?php

declare(strict_types=1);

use App\Modules\Ordering\Actions\PlaceOrderHold;
use App\Modules\Ordering\DTOs\OrderLineInput;
use App\Modules\Ordering\DTOs\PlaceOrderHoldInput;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Open the DB connection before waiting on the barrier so workers race on the lock, not connection setup.
DB::selectOne('SELECT 1');
$driver = DB::connection()->getDriverName();

/** @var array{
 *     tenant_id: int,
 *     event_id: int,
 *     customer_email: string,
 *     lines: list<array{ticket_type_id: int, quantity: int}>,
 *     start_at: float
 * } $payload
 */
$payload = json_decode((string) ($argv[1] ?? '{}'), true, 512, JSON_THROW_ON_ERROR);

$readyAt = microtime(true);
$late = $readyAt > $payload['start_at'];

$sleepMicros = (int) (($payload['start_at'] - $readyAt) * 1_000_000);
if ($sleepMicros > 0) {
    usleep($sleepMicros);
}

$lines = array_map(
    static fn (array $line): OrderLineInput => new OrderLineInput(
        ticketTypeId: (int) $line['ticket_type_id'],
        quantity: (int) $line['quantity'],
    ),
    $payload['lines'],
);

try {
    $order = $app->make(PlaceOrderHold::class)->handle(new PlaceOrderHoldInput(
        tenantId: (int) $payload['tenant_id'],
        eventId: (int) $payload['event_id'],
        customerEmail: (string) $payload['customer_email'],
        lines: $lines,
    ));

    echo json_encode([
        'status' => 'ok',
        'driver' => $driver,
        'late' => $late,
        'order_id' => $order->id,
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
