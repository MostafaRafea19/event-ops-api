<?php

declare(strict_types=1);

namespace App\Modules\Ordering\Exceptions;

use App\Modules\Ordering\Enums\OrderStatus;

final class InvalidOrderTransitionException extends OrderingException
{
    public static function between(OrderStatus $from, OrderStatus $to): self
    {
        return new self("Cannot transition order from [{$from->value}] to [{$to->value}].");
    }
}
