<?php

declare(strict_types=1);

namespace App\Modules\Catalog\DTOs;

final readonly class PricedLine
{
    /**
     * @param  list<array{rule_id: int, type: string, name: string, detail: string}>  $appliedRules
     */
    public function __construct(
        public int $baseUnitPriceMinor,
        public int $effectiveUnitPriceMinor,
        public int $quantity,
        public int $lineSubtotalMinor,
        public int $lineDiscountMinor,
        public int $lineTotalMinor,
        public string $currency,
        public array $appliedRules,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toSnapshot(): array
    {
        return [
            'base_unit_price_minor' => $this->baseUnitPriceMinor,
            'effective_unit_price_minor' => $this->effectiveUnitPriceMinor,
            'quantity' => $this->quantity,
            'line_subtotal_minor' => $this->lineSubtotalMinor,
            'line_discount_minor' => $this->lineDiscountMinor,
            'line_total_minor' => $this->lineTotalMinor,
            'currency' => $this->currency,
            'rounding' => 'integer_half_up',
            'applied_rules' => $this->appliedRules,
        ];
    }
}
