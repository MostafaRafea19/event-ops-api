<?php

declare(strict_types=1);

namespace App\Modules\Payments\Enums;

enum WebhookEventStatus: string
{
    case Received = 'received';
    case Processed = 'processed';
    case Failed = 'failed';
}
