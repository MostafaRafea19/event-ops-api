<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Actions;

use App\Models\User;
use App\Modules\Tenancy\Enums\TokenType;
use App\Modules\Tenancy\Models\PersonalAccessToken;
use App\Modules\Tenancy\Models\Tenant;
use Laravel\Sanctum\NewAccessToken;

final class CreatePartnerToken
{
    /**
     * @param  list<string>  $abilities
     */
    public function handle(
        User $issuer,
        Tenant $tenant,
        string $name,
        array $abilities,
        int $rateLimitPerMinute = 60,
    ): NewAccessToken {
        $newToken = $issuer->createToken($name, $abilities);

        /** @var PersonalAccessToken $accessToken */
        $accessToken = $newToken->accessToken;
        $accessToken->forceFill([
            'token_type' => TokenType::Partner,
            'tenant_id' => $tenant->id,
            'rate_limit_per_minute' => $rateLimitPerMinute,
        ])->save();

        return $newToken;
    }
}
