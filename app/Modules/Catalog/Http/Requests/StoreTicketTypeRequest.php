<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class StoreTicketTypeRequest extends FormRequest
{
    public const int MAX_PRICE_MINOR = 100_000_000;

    public const int MAX_CAPACITY = 1_000_000;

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
            'name' => ['required', 'string', 'max:150'],
            'base_price_minor' => ['required', 'integer', 'min:0', 'max:'.self::MAX_PRICE_MINOR],
            'capacity' => ['required', 'integer', 'min:0', 'max:'.self::MAX_CAPACITY],
            'sales_starts_at' => ['nullable', 'date'],
            'sales_ends_at' => ['nullable', 'date', 'after:sales_starts_at'],
        ];
    }
}
