<?php

declare(strict_types=1);

namespace App\Modules\Integration\Contracts;

use App\Modules\Integration\Models\OutboxMessage;

interface MessagePublisher
{
    public function publish(OutboxMessage $message): void;
}
