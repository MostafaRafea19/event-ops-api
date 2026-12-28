<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class CreatePartnerTokenRequest extends FormRequest
{
    public const array ALLOWED_ABILITIES = [
        'events:read',
        'orders:read',
        'orders:write',
    ];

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
            'name' => ['required', 'string', 'max:100'],
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => ['required', 'string', Rule::in(self::ALLOWED_ABILITIES)],
            'rate_limit_per_minute' => ['sometimes', 'integer', 'min:1', 'max:1000'],
        ];
    }
}
