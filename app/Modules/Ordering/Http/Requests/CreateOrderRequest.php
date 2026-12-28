<?php

declare(strict_types=1);

namespace App\Modules\Ordering\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class CreateOrderRequest extends FormRequest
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
            'event_id' => ['required', 'integer', 'min:1'],
            'customer_email' => ['required', 'email', 'max:255'],
            'promo_code' => ['nullable', 'string', 'max:64'],
            'lines' => ['required', 'array', 'min:1', 'max:50'],
            'lines.*.ticket_type_id' => ['required', 'integer', 'min:1'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:100'],
        ];
    }
}
