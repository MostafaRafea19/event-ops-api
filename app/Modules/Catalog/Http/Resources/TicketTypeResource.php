<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Resources;

use App\Modules\Catalog\Models\TicketType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TicketType
 */
final class TicketTypeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'event_id' => $this->event_id,
            'name' => $this->name,
            'base_price_minor' => $this->base_price_minor,
            'currency' => $this->event->currency,
            'capacity' => $this->capacity,
            'held_quantity' => $this->held_quantity,
            'sold_quantity' => $this->sold_quantity,
            'available_quantity' => $this->availableQuantity(),
            'sales_starts_at' => $this->sales_starts_at?->utc()->toIso8601String(),
            'sales_ends_at' => $this->sales_ends_at?->utc()->toIso8601String(),
        ];
    }
}
