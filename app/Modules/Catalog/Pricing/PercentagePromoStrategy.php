<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Pricing;

use App\Modules\Catalog\DTOs\PricingContext;
use App\Modules\Catalog\DTOs\PricingRuleData;
use App\Modules\Catalog\Enums\PriceRuleType;

final readonly class PercentagePromoStrategy implements PricingStrategy
{
    public function apply(PricingContext $context, PricingLineState $state): PricingLineState
    {
        if ($context->normalizedPromoCode === null) {
            return $state;
        }

        foreach ($context->rules as $rule) {
            if (! $this->matches($rule, $context) || $rule->discountPercent === null) {
                continue;
            }

            $discount = $state->lineSubtotal->percentageHalfUp($rule->discountPercent);

            return $state->withDiscount(
                discount: $discount,
                appliedRule: [
                    'rule_id' => $rule->id,
                    'type' => $rule->type->value,
                    'name' => $rule->name,
                    'detail' => "code={$rule->code},discount_percent={$rule->discountPercent}",
                ],
            );
        }

        return $state;
    }

    private function matches(PricingRuleData $rule, PricingContext $context): bool
    {
        return $rule->isActive
            && $rule->type === PriceRuleType::PercentagePromo
            && $rule->discountPercent !== null
            && $rule->code !== null
            && strtoupper($rule->code) === $context->normalizedPromoCode
            && $rule->appliesToTicketType($context->ticketTypeId)
            && $rule->isWithinWindow($context->at);
    }
}
