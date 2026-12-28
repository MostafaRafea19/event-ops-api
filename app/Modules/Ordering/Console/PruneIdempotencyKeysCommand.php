<?php

declare(strict_types=1);

namespace App\Modules\Ordering\Console;

use App\Modules\Ordering\Actions\PruneExpiredIdempotencyKeys;
use Illuminate\Console\Command;

final class PruneIdempotencyKeysCommand extends Command
{
    protected $signature = 'orders:prune-idempotency-keys';

    protected $description = 'Delete expired idempotency keys past their expires_at timestamp.';

    public function handle(PruneExpiredIdempotencyKeys $action): int
    {
        $deleted = $action->handle();

        $this->info("Pruned {$deleted} expired idempotency key(s).");

        return self::SUCCESS;
    }
}
