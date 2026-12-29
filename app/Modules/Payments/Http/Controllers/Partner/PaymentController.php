<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Partner;

use App\Modules\Payments\Actions\StartPayment;
use App\Modules\Payments\Http\Resources\PaymentResource;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PaymentController
{
    public function store(
        Request $request,
        int $order,
        TenantContext $context,
        StartPayment $action,
    ): JsonResponse {
        $payment = $action->handle($context->id(), $order);

        return (new PaymentResource($payment))->response($request)->setStatusCode(201);
    }
}
