<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Pricing;

use App\Modules\Catalog\DTOs\Money;

final readonly class PricingLineState
{
    /**
     * @param  list<array{rule_id: int, type: string, name: string, detail: string}>  $appliedRules
     */
    public function __construct(
        public Money $baseUnitPrice,
        public Money $effectiveUnitPrice,
        public Money $lineSubtotal,
        public Money $lineDiscount,
        public array $appliedRules = [],
    ) {}

    /**
     * @param  array{rule_id: int, type: string, name: string, detail: string}  $appliedRule
     */
    public function withEffectiveUnitPrice(Money $unitPrice, int $quantity, array $appliedRule): self
    {
        return new self(
            baseUnitPrice: $this->baseUnitPrice,
            effectiveUnitPrice: $unitPrice,
            lineSubtotal: $unitPrice->multiply($quantity),
            lineDiscount: $this->lineDiscount,
            appliedRules: [...$this->appliedRules, $appliedRule],
        );
    }

    /**
     * @param  array{rule_id: int, type: string, name: string, detail: string}  $appliedRule
     */
    public function withDiscount(Money $discount, array $appliedRule): self
    {
        $totalDiscount = $this->lineDiscount->add($discount);
        if ($totalDiscount->amountMinor > $this->lineSubtotal->amountMinor) {
            $totalDiscount = $this->lineSubtotal;
        }

        return new self(
            baseUnitPrice: $this->baseUnitPrice,
            effectiveUnitPrice: $this->effectiveUnitPrice,
            lineSubtotal: $this->lineSubtotal,
            lineDiscount: $totalDiscount,
            appliedRules: [...$this->appliedRules, $appliedRule],
        );
    }
}
