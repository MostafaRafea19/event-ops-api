<?php

declare(strict_types=1);

namespace App\Modules\Catalog\DTOs;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

final readonly class PricingContext
{
    public ?string $normalizedPromoCode;

    /**
     * @param  list<PricingRuleData>  $rules
     */
    public function __construct(
        public int $ticketTypeId,
        public int $basePriceMinor,
        public string $currency,
        public int $quantity,
        public CarbonImmutable $at,
        public array $rules,
        public ?string $promoCode = null,
    ) {
        if ($quantity <= 0) {
            throw new InvalidArgumentException('Quantity must be at least 1.');
        }

        $trimmed = $promoCode !== null ? strtoupper(trim($promoCode)) : null;
        $this->normalizedPromoCode = $trimmed !== '' ? $trimmed : null;
    }
}
