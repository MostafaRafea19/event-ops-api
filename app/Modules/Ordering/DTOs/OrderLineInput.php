<?php

declare(strict_types=1);

namespace App\Modules\Ordering\DTOs;

final readonly class OrderLineInput
{
    public function __construct(
        public int $ticketTypeId,
        public int $quantity,
    ) {}
}
