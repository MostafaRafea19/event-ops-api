<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Controllers\Admin;

use App\Models\User;
use App\Modules\Tenancy\Http\Resources\TenantResource;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MeController
{
    public function __invoke(Request $request, TenantContext $context): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return new JsonResponse([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ],
            'tenant' => (new TenantResource($context->tenant()))->resolve($request),
            'role' => $context->role()?->value,
        ]);
    }
}
