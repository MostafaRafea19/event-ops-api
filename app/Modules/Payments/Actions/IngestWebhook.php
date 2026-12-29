<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions;

use App\Modules\Payments\Contracts\PaymentGateway;
use App\Modules\Payments\Enums\WebhookEventStatus;
use App\Modules\Payments\Exceptions\InvalidWebhookSignatureException;
use App\Modules\Payments\Jobs\ProcessWebhookEventJob;
use App\Modules\Payments\Models\WebhookEvent;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

final readonly class IngestWebhook
{
    public function __construct(
        private PaymentGateway $gateway,
    ) {}

    /**
     * @return array{status: string, webhook_event_id: int|null}
     */
    public function handle(
        string $provider,
        string $rawBody,
        string $signatureHeader,
        string $timestampHeader,
        ?CarbonImmutable $now = null,
    ): array {
        $receivedAt = ($now ?? CarbonImmutable::now('UTC'))->utc();

        if ($provider !== $this->gateway->provider()) {
            throw InvalidWebhookSignatureException::invalid();
        }

        if (! $this->gateway->verifyWebhookSignature($rawBody, $signatureHeader, $timestampHeader, $receivedAt)) {
            throw InvalidWebhookSignatureException::invalid();
        }

        $parsed = $this->gateway->parseWebhookEvent($rawBody);

        try {
            /** @var WebhookEvent $webhookEvent */
            $webhookEvent = DB::transaction(static fn (): WebhookEvent => WebhookEvent::query()->create([
                'provider' => $provider,
                'event_id' => $parsed->eventId,
                'event_type' => $parsed->eventType,
                'raw_body' => $rawBody,
                'status' => WebhookEventStatus::Received,
                'attempts' => 0,
                'received_at' => $receivedAt,
            ]));
        } catch (UniqueConstraintViolationException) {
            return [
                'status' => 'duplicate',
                'webhook_event_id' => null,
            ];
        }

        try {
            ProcessWebhookEventJob::dispatch($webhookEvent->id);
        } catch (Throwable $e) {
            // Persisted as "received" so RecoverUnprocessedWebhooks will pick it up.
            report($e);
        }

        return [
            'status' => 'accepted',
            'webhook_event_id' => $webhookEvent->id,
        ];
    }
}
