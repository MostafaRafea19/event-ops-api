<?php

declare(strict_types=1);

namespace App\Modules\Payments\Exceptions;

use RuntimeException;

final class InvalidWebhookPayloadException extends RuntimeException
{
    public static function malformed(string $reason): self
    {
        return new self("Malformed webhook payload: {$reason}");
    }
}
