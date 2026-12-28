<?php

declare(strict_types=1);

namespace App\Modules\Ordering\Console;

use App\Modules\Ordering\Actions\ExpireOverdueOrders;
use Illuminate\Console\Command;

final class ExpireOverdueOrdersCommand extends Command
{
    protected $signature = 'orders:expire-holds {--batch=100 : Maximum overdue orders fetched per batch}';

    protected $description = 'Expire overdue pending order holds and release held ticket stock.';

    public function handle(ExpireOverdueOrders $action): int
    {
        $batchSize = max(1, (int) $this->option('batch'));
        $expired = $action->handle(batchSize: $batchSize);

        $this->info("Expired {$expired} overdue order(s).");

        return self::SUCCESS;
    }
}
