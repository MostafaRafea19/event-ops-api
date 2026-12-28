<?php

declare(strict_types=1);

namespace App\Modules\Ordering\DTOs;

final readonly class IdempotentOrderResult
{
    /**
     * @param  array<string, mixed>  $responseBody
     */
    public function __construct(
        public int $statusCode,
        public array $responseBody,
        public bool $replayed,
    ) {}
}
