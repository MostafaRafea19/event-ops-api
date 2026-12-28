<?php

declare(strict_types=1);

namespace App\Modules\Ordering\Actions;

use App\Modules\Ordering\DTOs\IdempotentOrderResult;
use App\Modules\Ordering\DTOs\OrderLineInput;
use App\Modules\Ordering\DTOs\PlaceOrderHoldInput;
use App\Modules\Ordering\Exceptions\IdempotencyConflictException;
use App\Modules\Ordering\Http\Resources\OrderResource;
use App\Modules\Ordering\Models\IdempotencyKey;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final readonly class PlaceIdempotentOrder
{
    private const int KEY_TTL_HOURS = 24;

    private const int MAX_CLAIM_ATTEMPTS = 3;

    private const int OUTER_TX_DEADLOCK_ATTEMPTS = 3;

    public function __construct(
        private PlaceOrderHold $placeOrderHold,
    ) {}

    public function handle(
        int $tenantId,
        int $tokenId,
        string $idempotencyKey,
        PlaceOrderHoldInput $input,
        ?Request $request = null,
    ): IdempotentOrderResult {
        $requestHash = $this->hashRequest($input);
        $now = ($input->now ?? CarbonImmutable::now('UTC'))->utc();

        for ($attempt = 1; $attempt <= self::MAX_CLAIM_ATTEMPTS; $attempt++) {
            $existing = $this->findExisting($tenantId, $tokenId, $idempotencyKey);
            if ($existing !== null) {
                return $this->replayOrConflict($existing, $requestHash, $idempotencyKey);
            }

            try {
                return DB::transaction(function () use (
                    $tenantId,
                    $tokenId,
                    $idempotencyKey,
                    $requestHash,
                    $input,
                    $now,
                    $request,
                ): IdempotentOrderResult {
                    /** @var IdempotencyKey $record */
                    $record = IdempotencyKey::query()->create([
                        'tenant_id' => $tenantId,
                        'token_id' => $tokenId,
                        'idempotency_key' => $idempotencyKey,
                        'request_hash' => $requestHash,
                        'order_id' => null,
                        'response_status' => 201,
                        'response_body' => [],
                        'expires_at' => $now->addHours(self::KEY_TTL_HOURS),
                    ]);

                    $order = $this->placeOrderHold->handle($input);
                    $body = [
                        'data' => (new OrderResource($order))->resolve($request),
                    ];

                    $record->order_id = $order->id;
                    $record->response_status = 201;
                    $record->response_body = $body;
                    $record->save();

                    return new IdempotentOrderResult(
                        statusCode: 201,
                        responseBody: $body,
                        replayed: false,
                    );
                }, self::OUTER_TX_DEADLOCK_ATTEMPTS);
            } catch (UniqueConstraintViolationException $e) {
                $existing = $this->findExisting($tenantId, $tokenId, $idempotencyKey);
                if ($existing !== null) {
                    return $this->replayOrConflict($existing, $requestHash, $idempotencyKey);
                }

                if ($attempt === self::MAX_CLAIM_ATTEMPTS) {
                    throw $e;
                }
            }
        }

        throw new \LogicException('Unreachable idempotency retry termination.');
    }

    private function findExisting(int $tenantId, int $tokenId, string $idempotencyKey): ?IdempotencyKey
    {
        return IdempotencyKey::query()
            ->where('tenant_id', $tenantId)
            ->where('token_id', $tokenId)
            ->where('idempotency_key', $idempotencyKey)
            ->first();
    }

    private function replayOrConflict(
        IdempotencyKey $existing,
        string $requestHash,
        string $idempotencyKey,
    ): IdempotentOrderResult {
        if (! hash_equals($existing->request_hash, $requestHash)) {
            throw IdempotencyConflictException::payloadMismatch($idempotencyKey);
        }

        return new IdempotentOrderResult(
            statusCode: $existing->response_status,
            responseBody: $existing->response_body,
            replayed: true,
        );
    }

    private function hashRequest(PlaceOrderHoldInput $input): string
    {
        $canonical = [
            'event_id' => $input->eventId,
            'customer_email' => strtolower(trim($input->customerEmail)),
            'promo_code' => $input->promoCode !== null ? strtoupper(trim($input->promoCode)) : null,
            'lines' => array_map(
                static fn (OrderLineInput $line): array => [
                    'ticket_type_id' => $line->ticketTypeId,
                    'quantity' => $line->quantity,
                ],
                $input->lines,
            ),
        ];

        return hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR));
    }
}
