<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Pricing;

use App\Modules\Catalog\DTOs\Money;
use App\Modules\Catalog\DTOs\PricingContext;
use App\Modules\Catalog\DTOs\PricingRuleData;
use App\Modules\Catalog\Enums\PriceRuleType;

final readonly class EarlyBirdStrategy implements PricingStrategy
{
    public function apply(PricingContext $context, PricingLineState $state): PricingLineState
    {
        $bestRule = null;

        foreach ($context->rules as $rule) {
            if (! $this->matches($rule, $context)) {
                continue;
            }

            if ($bestRule === null || $rule->overridePriceMinor < $bestRule->overridePriceMinor) {
                $bestRule = $rule;
            }
        }

        if ($bestRule === null || $bestRule->overridePriceMinor === null) {
            return $state;
        }

        return $state->withEffectiveUnitPrice(
            unitPrice: new Money($bestRule->overridePriceMinor, $context->currency),
            quantity: $context->quantity,
            appliedRule: [
                'rule_id' => $bestRule->id,
                'type' => $bestRule->type->value,
                'name' => $bestRule->name,
                'detail' => "override_unit_price={$bestRule->overridePriceMinor}",
            ],
        );
    }

    private function matches(PricingRuleData $rule, PricingContext $context): bool
    {
        return $rule->isActive
            && $rule->type === PriceRuleType::EarlyBird
            && $rule->ticketTypeId === $context->ticketTypeId
            && $rule->overridePriceMinor !== null
            && $rule->overridePriceMinor < $context->basePriceMinor
            && $rule->isWithinWindow($context->at);
    }
}
