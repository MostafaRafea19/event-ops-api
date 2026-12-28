<?php

declare(strict_types=1);

namespace App\Modules\Ordering\Exceptions;

final class InvalidOrderLineException extends OrderingException
{
    public static function emptyLines(): self
    {
        return new self('An order must contain at least one ticket line.');
    }

    public static function nonPositiveQuantity(int $ticketTypeId, int $quantity): self
    {
        return new self("Quantity for ticket type #{$ticketTypeId} must be greater than zero, got {$quantity}.");
    }

    public static function duplicateTicketType(int $ticketTypeId): self
    {
        return new self("Duplicate ticket type #{$ticketTypeId} in order lines.");
    }

    public static function ticketTypeNotInEvent(int $ticketTypeId, int $eventId): self
    {
        return new self("Ticket type #{$ticketTypeId} does not belong to event #{$eventId}.");
    }
}
