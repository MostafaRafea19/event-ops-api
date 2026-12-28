<?php

declare(strict_types=1);

namespace App\Modules\Ordering\Exceptions;

final class EventNotAvailableException extends OrderingException
{
    public static function notPublished(int $eventId): self
    {
        return new self("Event #{$eventId} is not published and cannot accept orders.");
    }

    public static function ended(int $eventId): self
    {
        return new self("Event #{$eventId} has already ended and cannot accept orders.");
    }
}
