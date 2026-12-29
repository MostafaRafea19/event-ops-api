<?php

declare(strict_types=1);

namespace App\Modules\Payments\Gateways;

use App\Modules\Ordering\Models\Order;
use App\Modules\Payments\Contracts\PaymentGateway;
use App\Modules\Payments\DTOs\ParsedWebhookEvent;
use App\Modules\Payments\DTOs\PaymentIntentResult;
use App\Modules\Payments\Exceptions\InvalidWebhookPayloadException;
use Carbon\CarbonImmutable;
use JsonException;

final readonly class FakeGateway implements PaymentGateway
{
    public const string PROVIDER = 'fake';

    public function __construct(
        private string $webhookSecret,
        private int $toleranceSeconds = 300,
    ) {}

    public function provider(): string
    {
        return self::PROVIDER;
    }

    public function createPaymentIntent(Order $order, string $idempotencyKey): PaymentIntentResult
    {
        $providerPaymentId = 'fake_pay_'.substr(hash('sha256', $idempotencyKey), 0, 24);
        $checkoutUrl = "https://fake-pay.local/checkout/{$providerPaymentId}";

        return new PaymentIntentResult(
            provider: self::PROVIDER,
            providerPaymentId: $providerPaymentId,
            checkoutUrl: $checkoutUrl,
            rawPayload: [
                'provider' => self::PROVIDER,
                'provider_payment_id' => $providerPaymentId,
                'idempotency_key' => $idempotencyKey,
                'order_number' => $order->order_number,
                'amount_minor' => $order->total_minor,
                'currency' => $order->currency,
            ],
        );
    }

    public function verifyWebhookSignature(
        string $rawBody,
        string $signatureHeader,
        string $timestampHeader,
        CarbonImmutable $now,
    ): bool {
        if ($this->webhookSecret === '' || $signatureHeader === '' || ! ctype_digit($timestampHeader)) {
            return false;
        }

        $timestamp = (int) $timestampHeader;
        if (abs($now->getTimestamp() - $timestamp) > $this->toleranceSeconds) {
            return false;
        }

        $expected = self::sign($rawBody, $timestamp, $this->webhookSecret);

        return hash_equals($expected, $signatureHeader);
    }

    public function parseWebhookEvent(string $rawBody): ParsedWebhookEvent
    {
        try {
            $decoded = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw InvalidWebhookPayloadException::malformed('invalid JSON');
        }

        if (! is_array($decoded)) {
            throw InvalidWebhookPayloadException::malformed('JSON root must be an object');
        }

        $eventId = $decoded['event_id'] ?? null;
        $eventType = $decoded['event_type'] ?? null;
        $providerPaymentId = $decoded['provider_payment_id'] ?? null;
        $amountMinor = $decoded['amount_minor'] ?? null;
        $currency = $decoded['currency'] ?? null;

        if (
            ! is_string($eventId) || trim($eventId) === ''
            || ! is_string($eventType) || ! in_array($eventType, ['payment.succeeded', 'payment.failed'], true)
            || ! is_string($providerPaymentId) || trim($providerPaymentId) === ''
            || ! is_int($amountMinor) || $amountMinor < 0
            || ! is_string($currency) || strlen(trim($currency)) !== 3
        ) {
            throw InvalidWebhookPayloadException::malformed('missing or invalid required fields');
        }

        /** @var array<string, mixed> $decoded */
        return new ParsedWebhookEvent(
            eventId: trim($eventId),
            eventType: $eventType,
            providerPaymentId: trim($providerPaymentId),
            amountMinor: $amountMinor,
            currency: strtoupper(trim($currency)),
            payload: $decoded,
        );
    }

    public static function sign(string $rawBody, int $timestamp, string $secret): string
    {
        return hash_hmac('sha256', "{$timestamp}.{$rawBody}", $secret);
    }
}
