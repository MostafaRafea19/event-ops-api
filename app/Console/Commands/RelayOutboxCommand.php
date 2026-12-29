<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Integration\Actions\RelayOutboxBatch;
use Illuminate\Console\Command;

final class RelayOutboxCommand extends Command
{
    private bool $shouldStop = false;

    protected $signature = 'outbox:relay
        {--once : Process a single batch and exit}
        {--batch= : Maximum rows to claim per batch}
        {--lease= : Lease duration in seconds}
        {--sleep= : Sleep duration in seconds when idle}';

    protected $description = 'Relay pending outbox messages to RabbitMQ using FOR UPDATE SKIP LOCKED';

    public function handle(RelayOutboxBatch $relay): int
    {
        $batchOption = $this->option('batch');
        $leaseOption = $this->option('lease');
        $sleepOption = $this->option('sleep');

        $batchSize = is_numeric($batchOption) ? (int) $batchOption : (int) config('outbox.relay.batch_size', 50);
        $leaseSeconds = is_numeric($leaseOption) ? (int) $leaseOption : (int) config('outbox.relay.lease_seconds', 30);
        $sleepSeconds = is_numeric($sleepOption) ? (int) $sleepOption : (int) config('outbox.relay.sleep_seconds', 1);

        if ((bool) $this->option('once')) {
            $published = $relay->handle(batchSize: $batchSize, leaseSeconds: $leaseSeconds);
            $this->info("Published {$published} outbox message(s).");

            return self::SUCCESS;
        }

        $this->info('Starting outbox relay loop...');

        if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            $stopHandler = function (): void {
                $this->shouldStop = true;
            };
            pcntl_signal(SIGTERM, $stopHandler);
            pcntl_signal(SIGINT, $stopHandler);
        }

        while (! $this->shouldStop) {
            $published = $relay->handle(batchSize: $batchSize, leaseSeconds: $leaseSeconds);

            if ($published === 0) {
                sleep(max(1, $sleepSeconds));
            }
        }

        return self::SUCCESS;
    }
}
