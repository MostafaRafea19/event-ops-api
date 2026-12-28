<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Resources;

use App\Modules\Catalog\Models\PriceRule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PriceRule
 */
final class PriceRuleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'event_id' => $this->event_id,
            'ticket_type_id' => $this->ticket_type_id,
            'type' => $this->type->value,
            'name' => $this->name,
            'code' => $this->code,
            'override_price_minor' => $this->override_price_minor,
            'discount_percent' => $this->discount_percent,
            'starts_at' => $this->starts_at?->utc()->toIso8601String(),
            'ends_at' => $this->ends_at?->utc()->toIso8601String(),
            'is_active' => $this->is_active,
        ];
    }
}
