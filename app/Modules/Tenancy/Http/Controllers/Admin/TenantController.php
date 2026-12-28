<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Controllers\Admin;

use App\Http\Responses\ProblemDetails;
use App\Modules\Tenancy\Http\Resources\TenantResource;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class TenantController
{
    public function show(Request $request, int $tenant, TenantContext $context): JsonResponse
    {
        if ($tenant !== $context->id()) {
            return ProblemDetails::notFound('The requested tenant was not found.');
        }

        return (new TenantResource($context->tenant()))->response($request);
    }
}
