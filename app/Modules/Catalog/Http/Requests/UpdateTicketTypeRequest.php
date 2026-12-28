<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class UpdateTicketTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:150'],
            'base_price_minor' => ['sometimes', 'integer', 'min:0', 'max:'.StoreTicketTypeRequest::MAX_PRICE_MINOR],
            'capacity' => ['sometimes', 'integer', 'min:0', 'max:'.StoreTicketTypeRequest::MAX_CAPACITY],
            'sales_starts_at' => ['nullable', 'date'],
            'sales_ends_at' => ['nullable', 'date'],
        ];
    }
}
