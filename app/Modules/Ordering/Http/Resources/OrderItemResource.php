<?php

declare(strict_types=1);

namespace App\Modules\Ordering\Http\Resources;

use App\Modules\Ordering\Models\OrderItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin OrderItem
 */
final class OrderItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'ticket_type_id' => $this->ticket_type_id,
            'ticket_type_name' => $this->ticket_type_name,
            'currency' => $this->currency,
            'quantity' => $this->quantity,
            'base_unit_price_minor' => $this->base_unit_price_minor,
            'effective_unit_price_minor' => $this->effective_unit_price_minor,
            'line_subtotal_minor' => $this->line_subtotal_minor,
            'line_discount_minor' => $this->line_discount_minor,
            'line_total_minor' => $this->line_total_minor,
            'pricing_snapshot' => $this->pricing_snapshot,
        ];
    }
}
