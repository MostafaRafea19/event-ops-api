<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Responses\ProblemDetails;
use App\Models\User;
use App\Modules\Tenancy\Enums\TokenType;
use App\Modules\Tenancy\Models\PersonalAccessToken;
use App\Modules\Tenancy\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class ResolvePartnerTenant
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
            || $token->token_type !== TokenType::Partner
            || $token->tenant_id === null
        ) {
            return ProblemDetails::forbidden('A tenant-scoped partner token is required.');
        }

        $tenant = $token->tenant()->first();
        if ($tenant === null) {
            return ProblemDetails::notFound('The requested tenant was not found.');
        }

        $this->tenantContext->set($tenant, null);

        return $next($request);
    }
}
