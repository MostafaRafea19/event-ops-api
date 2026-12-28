<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Pricing;

use App\Modules\Catalog\DTOs\Money;
use App\Modules\Catalog\DTOs\PricingContext;

final readonly class BasePriceStrategy implements PricingStrategy
{
    public function apply(PricingContext $context, PricingLineState $state): PricingLineState
    {
        $base = new Money($context->basePriceMinor, $context->currency);

        return new PricingLineState(
            baseUnitPrice: $base,
            effectiveUnitPrice: $base,
            lineSubtotal: $base->multiply($context->quantity),
            lineDiscount: new Money(0, $context->currency),
            appliedRules: [],
        );
    }
}
