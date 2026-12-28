<?php

declare(strict_types=1);

namespace App\Modules\Catalog\DTOs;

use App\Modules\Catalog\Enums\PriceRuleType;
use App\Modules\Catalog\Models\PriceRule;
use Carbon\CarbonImmutable;

final readonly class PricingRuleData
{
    public function __construct(
        public int $id,
        public PriceRuleType $type,
        public string $name,
        public ?int $ticketTypeId,
        public ?string $code,
        public ?int $overridePriceMinor,
        public ?int $discountPercent,
        public ?CarbonImmutable $startsAt,
        public ?CarbonImmutable $endsAt,
        public bool $isActive,
    ) {}

    public static function fromModel(PriceRule $rule): self
    {
        return new self(
            id: $rule->id,
            type: $rule->type,
            name: $rule->name,
            ticketTypeId: $rule->ticket_type_id,
            code: $rule->code,
            overridePriceMinor: $rule->override_price_minor,
            discountPercent: $rule->discount_percent,
            startsAt: $rule->starts_at?->toImmutable(),
            endsAt: $rule->ends_at?->toImmutable(),
            isActive: $rule->is_active,
        );
    }

    public function appliesToTicketType(int $ticketTypeId): bool
    {
        return $this->ticketTypeId === null || $this->ticketTypeId === $ticketTypeId;
    }

    /**
     * Half-open window check: starts_at <= at < ends_at.
     */
    public function isWithinWindow(CarbonImmutable $at): bool
    {
        $utc = $at->utc();

        if ($this->startsAt !== null && $utc->lt($this->startsAt->utc())) {
            return false;
        }

        if ($this->endsAt !== null && $utc->gte($this->endsAt->utc())) {
            return false;
        }

        return true;
    }
}
