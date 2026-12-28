<?php

declare(strict_types=1);

namespace App\Modules\Ordering\Exceptions;

final class IdempotencyConflictException extends OrderingException
{
    public static function payloadMismatch(string $key): self
    {
        return new self("Idempotency-Key [{$key}] was already used with a different request payload.");
    }
}
