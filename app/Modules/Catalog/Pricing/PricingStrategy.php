<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Pricing;

use App\Modules\Catalog\DTOs\PricingContext;

interface PricingStrategy
{
    public function apply(PricingContext $context, PricingLineState $state): PricingLineState;
}
