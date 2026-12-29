<?php

declare(strict_types=1);

namespace App\Modules\Integration\Enums;

enum OutboxStatus: string
{
    case Pending = 'pending';
    case Published = 'published';
}
