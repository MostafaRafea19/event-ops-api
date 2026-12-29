<?php

declare(strict_types=1);

namespace App\Modules\Payments\Exceptions;

use RuntimeException;

final class InvalidWebhookSignatureException extends RuntimeException
{
    public static function invalid(): self
    {
        return new self('Webhook signature or timestamp is invalid.');
    }
}
