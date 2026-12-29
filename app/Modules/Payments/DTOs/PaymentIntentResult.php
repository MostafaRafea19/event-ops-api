<?php

declare(strict_types=1);

namespace App\Modules\Payments\DTOs;

final readonly class PaymentIntentResult
{
    /**
     * @param  array<string, mixed>  $rawPayload
     */
    public function __construct(
        public string $provider,
        public string $providerPaymentId,
        public string $checkoutUrl,
        public array $rawPayload,
    ) {}
}
