<?php

declare(strict_types=1);

namespace App\Modules\Ordering\Http\Resources;

use App\Modules\Ordering\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Order
 */
final class OrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'tenant_id' => $this->tenant_id,
            'event_id' => $this->event_id,
            'order_number' => $this->order_number,
            'status' => $this->status->value,
            'customer_email' => $this->customer_email,
            'promo_code' => $this->promo_code,
            'currency' => $this->currency,
            'subtotal_minor' => $this->subtotal_minor,
            'discount_minor' => $this->discount_minor,
            'total_minor' => $this->total_minor,
            'expires_at' => $this->expires_at?->utc()->toIso8601String(),
            'paid_at' => $this->paid_at?->utc()->toIso8601String(),
            'expired_at' => $this->expired_at?->utc()->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->utc()->toIso8601String(),
            'created_at' => $this->created_at?->utc()->toIso8601String(),
            'items' => OrderItemResource::collection($this->whenLoaded('items')),
        ];
    }
}
