<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

use App\Modules\Ordering\Models\Order;
use App\Modules\Payments\DTOs\ParsedWebhookEvent;
use App\Modules\Payments\DTOs\PaymentIntentResult;
use Carbon\CarbonImmutable;

interface PaymentGateway
{
    public function provider(): string;

    public function createPaymentIntent(Order $order, string $idempotencyKey): PaymentIntentResult;

    public function verifyWebhookSignature(
        string $rawBody,
        string $signatureHeader,
        string $timestampHeader,
        CarbonImmutable $now,
    ): bool;

    public function parseWebhookEvent(string $rawBody): ParsedWebhookEvent;
}
