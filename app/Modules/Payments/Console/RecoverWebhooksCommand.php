<?php

declare(strict_types=1);

namespace App\Modules\Payments\Console;

use App\Modules\Payments\Actions\RecoverUnprocessedWebhooks;
use Illuminate\Console\Command;

final class RecoverWebhooksCommand extends Command
{
    protected $signature = 'payments:recover-webhooks {--grace=300 : Minimum age in seconds before re-dispatching} {--batch=100 : Maximum events per batch}';

    protected $description = 'Re-dispatch unprocessed webhook events whose initial queue dispatch failed.';

    public function handle(RecoverUnprocessedWebhooks $action): int
    {
        $grace = max(0, (int) $this->option('grace'));
        $batch = max(1, (int) $this->option('batch'));

        $count = $action->handle(graceSeconds: $grace, batchSize: $batch);

        $this->info("Dispatched {$count} unprocessed webhook event(s).");

        return self::SUCCESS;
    }
}
