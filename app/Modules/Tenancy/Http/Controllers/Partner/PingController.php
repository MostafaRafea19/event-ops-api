<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Controllers\Partner;

use App\Models\User;
use App\Modules\Tenancy\Http\Resources\TenantResource;
use App\Modules\Tenancy\Models\PersonalAccessToken;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PingController
{
    public function __invoke(Request $request, TenantContext $context): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $token = $user->currentAccessToken();

        return new JsonResponse([
            'status' => 'ok',
            'tenant' => (new TenantResource($context->tenant()))->resolve($request),
            'abilities' => $token instanceof PersonalAccessToken ? $token->abilities : [],
            'rate_limit_per_minute' => $token instanceof PersonalAccessToken ? ($token->rate_limit_per_minute ?? 60) : 60,
        ]);
    }
}
