<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Controllers\Admin;

use App\Models\User;
use App\Modules\Tenancy\Actions\CreatePartnerToken;
use App\Modules\Tenancy\Http\Requests\CreatePartnerTokenRequest;
use App\Modules\Tenancy\Models\PersonalAccessToken;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

final class PartnerTokenController
{
    public function store(
        CreatePartnerTokenRequest $request,
        TenantContext $context,
        CreatePartnerToken $action,
    ): JsonResponse {
        $tenant = $context->tenant();
        Gate::authorize('managePartnerTokens', $tenant);

        /** @var User $user */
        $user = $request->user();

        /** @var string $name */
        $name = $request->validated('name');
        /** @var list<string> $abilities */
        $abilities = $request->validated('abilities');
        /** @var int $rateLimit */
        $rateLimit = (int) $request->validated('rate_limit_per_minute', 60);

        $newToken = $action->handle($user, $tenant, $name, $abilities, $rateLimit);

        /** @var PersonalAccessToken $accessToken */
        $accessToken = $newToken->accessToken;

        return new JsonResponse([
            'id' => $accessToken->id,
            'name' => $accessToken->name,
            'tenant_id' => $accessToken->tenant_id,
            'abilities' => $accessToken->abilities,
            'rate_limit_per_minute' => $accessToken->rate_limit_per_minute,
            'token' => $newToken->plainTextToken,
        ], 201);
    }
}
