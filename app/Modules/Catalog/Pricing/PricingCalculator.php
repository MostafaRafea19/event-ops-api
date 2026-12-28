<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Pricing;

use App\Modules\Catalog\DTOs\Money;
use App\Modules\Catalog\DTOs\PricedLine;
use App\Modules\Catalog\DTOs\PricingContext;

/**
 * Evaluates pricing strategies in fixed order:
 * 1. BasePriceStrategy
 * 2. EarlyBirdStrategy (lowest matching active override unit price)
 * 3. PercentagePromoStrategy (integer half-up discount on line subtotal)
 */
final readonly class PricingCalculator
{
    /**
     * @param  list<PricingStrategy>  $strategies
     */
    public function __construct(
        private array $strategies,
    ) {}

    public static function default(): self
    {
        return new self([
            new BasePriceStrategy,
            new EarlyBirdStrategy,
            new PercentagePromoStrategy,
        ]);
    }

    public function calculate(PricingContext $context): PricedLine
    {
        $zero = new Money(0, $context->currency);
        $state = new PricingLineState(
            baseUnitPrice: $zero,
            effectiveUnitPrice: $zero,
            lineSubtotal: $zero,
            lineDiscount: $zero,
        );

        foreach ($this->strategies as $strategy) {
            $state = $strategy->apply($context, $state);
        }

        $lineTotal = $state->lineSubtotal->subtract($state->lineDiscount);

        return new PricedLine(
            baseUnitPriceMinor: $state->baseUnitPrice->amountMinor,
            effectiveUnitPriceMinor: $state->effectiveUnitPrice->amountMinor,
            quantity: $context->quantity,
            lineSubtotalMinor: $state->lineSubtotal->amountMinor,
            lineDiscountMinor: $state->lineDiscount->amountMinor,
            lineTotalMinor: $lineTotal->amountMinor,
            currency: $lineTotal->currency,
            appliedRules: $state->appliedRules,
        );
    }
}
