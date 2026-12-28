<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Resources;

use App\Modules\Catalog\DTOs\PricedLine;
use App\Modules\Catalog\Models\TicketType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class PartnerTicketAvailabilityResource extends JsonResource
{
    public function __construct(
        private readonly TicketType $ticketType,
        private readonly PricedLine $pricedLine,
    ) {
        parent::__construct($ticketType);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ticketType->id,
            'name' => $this->ticketType->name,
            'currency' => $this->pricedLine->currency,
            'base_price_minor' => $this->ticketType->base_price_minor,
            'effective_price_minor' => $this->pricedLine->effectiveUnitPriceMinor,
            'capacity' => $this->ticketType->capacity,
            'held_quantity' => $this->ticketType->held_quantity,
            'sold_quantity' => $this->ticketType->sold_quantity,
            'available_quantity' => $this->ticketType->availableQuantity(),
            'sales_starts_at' => $this->ticketType->sales_starts_at?->utc()->toIso8601String(),
            'sales_ends_at' => $this->ticketType->sales_ends_at?->utc()->toIso8601String(),
        ];
    }
}
