<?php

declare(strict_types=1);

use App\Modules\Tenancy\Http\Controllers\Admin\MeController;
use App\Modules\Tenancy\Http\Controllers\Admin\PartnerTokenController;
use App\Modules\Tenancy\Http\Controllers\Admin\TenantController;
use App\Modules\Tenancy\Http\Controllers\AuthController;
use App\Modules\Tenancy\Http\Controllers\Partner\PingController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::post('/auth/login', [AuthController::class, 'login']);

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::post('/auth/logout', [AuthController::class, 'logout']);

        Route::prefix('admin')
            ->middleware('tenant.admin')
            ->group(function (): void {
                Route::get('/me', MeController::class);
                Route::get('/tenants/{tenant}', [TenantController::class, 'show'])->whereNumber('tenant');
                Route::post('/partner-tokens', [PartnerTokenController::class, 'store']);
            });

        Route::prefix('partner')
            ->middleware(['tenant.partner', 'throttle:partner-api'])
            ->group(function (): void {
                Route::get('/ping', PingController::class)->middleware('ability:events:read');
            });
    });
});
