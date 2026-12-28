<?php

declare(strict_types=1);

namespace App\Modules\Ordering\Exceptions;

final class InsufficientStockException extends OrderingException
{
    public static function forTicketType(int $ticketTypeId, int $requested, int $available): self
    {
        return new self("Insufficient stock for ticket type #{$ticketTypeId}: requested {$requested}, available {$available}.");
    }
}
