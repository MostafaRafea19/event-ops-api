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

        $matched = null;
        foreach ($context->rules as $rule) {
            if (! $this->matches($rule, $context)) {
                continue;
            }

            // Prefer ticket-type-specific promo over event-wide promo if both exist.
            if ($matched === null || ($rule->ticketTypeId !== null && $matched->ticketTypeId === null)) {
                $matched = $rule;
            }
        }

        if ($matched === null || $matched->discountPercent === null) {
            return $state;
        }

        $discount = $state->lineSubtotal->percentageHalfUp($matched->discountPercent);

        return $state->withDiscount(
            discount: $discount,
            appliedRule: [
                'rule_id' => $matched->id,
                'type' => $matched->type->value,
                'name' => $matched->name,
                'detail' => "code={$matched->code},discount_percent={$matched->discountPercent}",
            ],
        );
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
