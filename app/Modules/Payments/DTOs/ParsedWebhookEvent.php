<?php

declare(strict_types=1);

namespace App\Modules\Payments\DTOs;

final readonly class ParsedWebhookEvent
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $eventId,
        public string $eventType,
        public string $providerPaymentId,
        public int $amountMinor,
        public string $currency,
        public array $payload,
    ) {}
}
