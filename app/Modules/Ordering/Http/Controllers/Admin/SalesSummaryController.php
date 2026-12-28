<?php

declare(strict_types=1);

namespace App\Modules\Ordering\Http\Controllers\Admin;

use App\Modules\Ordering\Actions\GetSalesSummary;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SalesSummaryController
{
    public function __invoke(Request $request, TenantContext $context, GetSalesSummary $action): JsonResponse
    {
        $rawEventId = $request->query('event_id');
        $eventId = is_string($rawEventId) && ctype_digit($rawEventId) ? (int) $rawEventId : null;

        return new JsonResponse([
            'data' => $action->handle($context->tenant(), $eventId),
        ]);
    }
}
