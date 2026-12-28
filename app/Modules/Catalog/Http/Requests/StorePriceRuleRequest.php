<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Requests;

use App\Modules\Catalog\Enums\PriceRuleType;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StorePriceRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $code = $this->input('code');
        if (is_string($code)) {
            $trimmed = strtoupper(trim($code));
            $this->merge(['code' => $trimmed !== '' ? $trimmed : null]);
        }
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $tenantId = app(TenantContext::class)->id();
        $eventId = (int) $this->route('event');

        return [
            'ticket_type_id' => ['nullable', 'required_if:type,early_bird', 'integer'],
            'type' => ['required', Rule::enum(PriceRuleType::class)],
            'name' => ['required', 'string', 'max:150'],
            'code' => [
                'nullable',
                'required_if:type,percentage_promo',
                'prohibited_if:type,early_bird',
                'string',
                'max:64',
                Rule::unique('price_rules', 'code')
                    ->where('tenant_id', $tenantId)
                    ->where('event_id', $eventId),
            ],
            'override_price_minor' => [
                'nullable',
                'required_if:type,early_bird',
                'prohibited_if:type,percentage_promo',
                'integer',
                'min:0',
                'max:'.StoreTicketTypeRequest::MAX_PRICE_MINOR,
            ],
            'discount_percent' => [
                'nullable',
                'required_if:type,percentage_promo',
                'prohibited_if:type,early_bird',
                'integer',
                'min:1',
                'max:100',
            ],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after:starts_at'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
