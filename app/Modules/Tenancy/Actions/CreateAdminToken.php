<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Actions;

use App\Models\User;
use App\Modules\Tenancy\Enums\TokenType;
use App\Modules\Tenancy\Models\PersonalAccessToken;
use Laravel\Sanctum\NewAccessToken;

final class CreateAdminToken
{
    public function handle(User $user, string $deviceName = 'admin-api'): NewAccessToken
    {
        $newToken = $user->createToken($deviceName, ['*']);

        /** @var PersonalAccessToken $accessToken */
        $accessToken = $newToken->accessToken;
        $accessToken->forceFill([
            'token_type' => TokenType::Admin,
            'tenant_id' => null,
        ])->save();

        return $newToken;
    }
}
