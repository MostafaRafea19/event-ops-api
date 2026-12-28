<?php

declare(strict_types=1);

namespace App\Modules\Ordering\Exceptions;

final class TicketSalesClosedException extends OrderingException
{
    public static function forTicketType(int $ticketTypeId): self
    {
        return new self("Sales are currently closed for ticket type #{$ticketTypeId}.");
    }
}
