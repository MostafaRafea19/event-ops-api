<?php

declare(strict_types=1);

namespace App\Modules\Ordering\DTOs;

use Carbon\CarbonImmutable;

final readonly class PlaceOrderHoldInput
{
    /**
     * @param  list<OrderLineInput>  $lines
     */
    public function __construct(
        public int $tenantId,
        public int $eventId,
        public string $customerEmail,
        public array $lines,
        public ?string $promoCode = null,
        public ?CarbonImmutable $now = null,
    ) {}
}
