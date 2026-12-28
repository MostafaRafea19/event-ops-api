<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Actions;

use App\Modules\Catalog\Enums\PriceRuleType;
use App\Modules\Catalog\Models\Event;
use App\Modules\Catalog\Models\PriceRule;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

final class UpsertPriceRule
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function create(Event $event, array $data): PriceRule
    {
        $attributes = $this->prepareAttributes($event, $data);

        return $event->priceRules()->create([
            'tenant_id' => $event->tenant_id,
            ...$attributes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Event $event, PriceRule $priceRule, array $data): PriceRule
    {
        $merged = [
            'ticket_type_id' => array_key_exists('ticket_type_id', $data) ? $data['ticket_type_id'] : $priceRule->ticket_type_id,
            'type' => array_key_exists('type', $data) ? $data['type'] : $priceRule->type->value,
            'name' => array_key_exists('name', $data) ? $data['name'] : $priceRule->name,
            'code' => array_key_exists('code', $data) ? $data['code'] : $priceRule->code,
            'override_price_minor' => array_key_exists('override_price_minor', $data) ? $data['override_price_minor'] : $priceRule->override_price_minor,
            'discount_percent' => array_key_exists('discount_percent', $data) ? $data['discount_percent'] : $priceRule->discount_percent,
            'starts_at' => array_key_exists('starts_at', $data) ? $data['starts_at'] : $priceRule->starts_at?->toIso8601String(),
            'ends_at' => array_key_exists('ends_at', $data) ? $data['ends_at'] : $priceRule->ends_at?->toIso8601String(),
            'is_active' => array_key_exists('is_active', $data) ? $data['is_active'] : $priceRule->is_active,
        ];

        $priceRule->fill($this->prepareAttributes($event, $merged))->save();

        return $priceRule->refresh();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function prepareAttributes(Event $event, array $data): array
    {
        $ticketTypeId = isset($data['ticket_type_id']) ? (int) $data['ticket_type_id'] : null;

        if ($ticketTypeId !== null) {
            $belongsToEvent = $event->ticketTypes()
                ->where('tenant_id', $event->tenant_id)
                ->whereKey($ticketTypeId)
                ->exists();

            if (! $belongsToEvent) {
                throw ValidationException::withMessages([
                    'ticket_type_id' => ['The selected ticket type does not belong to this event.'],
                ]);
            }
        }

        $type = PriceRuleType::from((string) $data['type']);
        $startsAt = isset($data['starts_at'])
            ? CarbonImmutable::parse((string) $data['starts_at'])->utc()
            : null;
        $endsAt = isset($data['ends_at'])
            ? CarbonImmutable::parse((string) $data['ends_at'])->utc()
            : null;

        if ($startsAt !== null && $endsAt !== null && $endsAt->lessThan($startsAt)) {
            throw ValidationException::withMessages([
                'ends_at' => ['The end time must be on or after the start time.'],
            ]);
        }

        $code = isset($data['code']) && is_string($data['code']) && trim($data['code']) !== ''
            ? strtoupper(trim($data['code']))
            : null;

        return [
            'ticket_type_id' => $ticketTypeId,
            'type' => $type,
            'name' => (string) $data['name'],
            'code' => $type === PriceRuleType::PercentagePromo ? $code : null,
            'override_price_minor' => $type === PriceRuleType::EarlyBird ? (int) $data['override_price_minor'] : null,
            'discount_percent' => $type === PriceRuleType::PercentagePromo ? (int) $data['discount_percent'] : null,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'is_active' => (bool) ($data['is_active'] ?? true),
        ];
    }
}
