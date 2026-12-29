<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schedule;

Schedule::command('orders:expire-holds')->everyMinute()->withoutOverlapping(5);
Schedule::command('orders:prune-idempotency-keys')->daily()->withoutOverlapping(5);
Schedule::command('payments:recover-webhooks')->everyMinute()->withoutOverlapping(5);
