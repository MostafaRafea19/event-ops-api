<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Controllers;

use App\Http\Responses\ProblemDetails;
use App\Models\User;
use App\Modules\Tenancy\Actions\CreateAdminToken;
use App\Modules\Tenancy\Http\Requests\LoginRequest;
use App\Modules\Tenancy\Models\PersonalAccessToken;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;

final class AuthController
{
    public function login(LoginRequest $request, CreateAdminToken $createAdminToken): JsonResponse
    {
        /** @var string $email */
        $email = $request->validated('email');
        /** @var string $password */
        $password = $request->validated('password');
        /** @var string $deviceName */
        $deviceName = $request->validated('device_name', 'admin-api');

        $user = User::query()
            ->with('tenants')
            ->where('email', $email)
            ->first();

        if ($user === null || ! Hash::check($password, $user->password)) {
            return ProblemDetails::unauthorized('Invalid credentials.');
        }

        $token = $createAdminToken->handle($user, $deviceName);

        return new JsonResponse([
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ],
            'tenants' => $user->tenants->map(static fn (Tenant $tenant): array => [
                'id' => $tenant->id,
                'name' => $tenant->name,
                'slug' => $tenant->slug,
                'default_currency' => $tenant->default_currency,
                'role' => $tenant->pivot?->getAttribute('role'),
            ])->values()->all(),
        ]);
    }

    public function logout(Request $request): Response
    {
        $user = $request->user();
        if ($user instanceof User) {
            $token = $user->currentAccessToken();
            if ($token instanceof PersonalAccessToken) {
                $token->delete();
            }
        }

        return new Response(status: 204);
    }
}
