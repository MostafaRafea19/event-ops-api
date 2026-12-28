<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Responses\ProblemDetails;
use App\Models\User;
use App\Modules\Tenancy\Enums\TenantRole;
use App\Modules\Tenancy\Enums\TokenType;
use App\Modules\Tenancy\Models\PersonalAccessToken;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class ResolveAdminTenant
{
    public function __construct(
        private TenantContext $tenantContext,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return ProblemDetails::unauthorized();
        }

        $token = $user->currentAccessToken();
        if (
            ! $token instanceof PersonalAccessToken
            || $token->token_type !== TokenType::Admin
            || $token->tenant_id !== null
        ) {
            return ProblemDetails::forbidden('An admin token is required to access admin endpoints.');
        }

        $rawTenantId = $request->header('X-Tenant-Id');
        if (! is_string($rawTenantId) || ! ctype_digit($rawTenantId) || (int) $rawTenantId <= 0) {
            return ProblemDetails::badRequest('The X-Tenant-Id header is required and must be a positive integer.');
        }

        $tenantId = (int) $rawTenantId;

        /** @var Tenant|null $tenant */
        $tenant = $user->tenants()
            ->where('tenants.id', $tenantId)
            ->first();

        if ($tenant === null) {
            return ProblemDetails::notFound('The requested tenant was not found.');
        }

        /** @var string|null $rawRole */
        $rawRole = $tenant->pivot?->getAttribute('role');
        $role = is_string($rawRole) ? TenantRole::tryFrom($rawRole) : null;

        if ($role === null) {
            return ProblemDetails::forbidden('Invalid tenant membership role.');
        }

        $this->tenantContext->set($tenant, $role);

        return $next($request);
    }
}
