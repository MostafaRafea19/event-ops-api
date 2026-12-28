<?php

declare(strict_types=1);

namespace App\Modules\Ordering\Http\Controllers\Partner;

use App\Http\Responses\ProblemDetails;
use App\Models\User;
use App\Modules\Ordering\Actions\PlaceIdempotentOrder;
use App\Modules\Ordering\DTOs\OrderLineInput;
use App\Modules\Ordering\DTOs\PlaceOrderHoldInput;
use App\Modules\Ordering\Http\Requests\CreateOrderRequest;
use App\Modules\Ordering\Http\Resources\OrderResource;
use App\Modules\Tenancy\Models\PersonalAccessToken;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\JsonResponse;

final class OrderController
{
    public function store(
        CreateOrderRequest $request,
        TenantContext $context,
        PlaceIdempotentOrder $action,
    ): JsonResponse {
        $rawKey = $request->header('Idempotency-Key');
        $idempotencyKey = is_string($rawKey) ? trim($rawKey) : '';

        if ($idempotencyKey === '' || strlen($idempotencyKey) > 128) {
            return ProblemDetails::badRequest('The Idempotency-Key header is required and must be 1-128 characters.');
        }

        /** @var User $user */
        $user = $request->user();
        /** @var PersonalAccessToken $token */
        $token = $user->currentAccessToken();

        /** @var list<array{ticket_type_id: int|string, quantity: int|string}> $rawLines */
        $rawLines = $request->validated('lines');
        $lines = array_map(
            static fn (array $line): OrderLineInput => new OrderLineInput(
                ticketTypeId: (int) $line['ticket_type_id'],
                quantity: (int) $line['quantity'],
            ),
            $rawLines,
        );

        /** @var string|null $promoCode */
        $promoCode = $request->validated('promo_code');

        $result = $action->handle(
            tenantId: $context->id(),
            tokenId: (int) $token->id,
            idempotencyKey: $idempotencyKey,
            input: new PlaceOrderHoldInput(
                tenantId: $context->id(),
                eventId: (int) $request->validated('event_id'),
                customerEmail: (string) $request->validated('customer_email'),
                lines: $lines,
                promoCode: $promoCode,
            ),
            request: $request,
        );

        return new JsonResponse(
            data: $result->responseBody,
            status: $result->statusCode,
            headers: ['Idempotency-Replayed' => $result->replayed ? 'true' : 'false'],
        );
    }

    public function show(int $order, TenantContext $context): OrderResource
    {
        $model = $context->tenant()->orders()->with('items')->findOrFail($order);

        return new OrderResource($model);
    }
}
