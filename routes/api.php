<?php

declare(strict_types=1);

use App\Modules\Catalog\Http\Controllers\Admin\EventController as AdminEventController;
use App\Modules\Catalog\Http\Controllers\Admin\PriceRuleController as AdminPriceRuleController;
use App\Modules\Catalog\Http\Controllers\Admin\TicketTypeController as AdminTicketTypeController;
use App\Modules\Catalog\Http\Controllers\Partner\EventController as PartnerEventController;
use App\Modules\Ordering\Http\Controllers\Admin\OrderController as AdminOrderController;
use App\Modules\Ordering\Http\Controllers\Admin\SalesSummaryController as AdminSalesSummaryController;
use App\Modules\Ordering\Http\Controllers\Partner\OrderController as PartnerOrderController;
use App\Modules\Payments\Http\Controllers\Partner\PaymentController as PartnerPaymentController;
use App\Modules\Payments\Http\Controllers\WebhookController;
use App\Modules\Tenancy\Http\Controllers\Admin\MeController;
use App\Modules\Tenancy\Http\Controllers\Admin\PartnerTokenController;
use App\Modules\Tenancy\Http\Controllers\Admin\TenantController;
use App\Modules\Tenancy\Http\Controllers\AuthController;
use App\Modules\Tenancy\Http\Controllers\Partner\PingController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:auth-login');
    Route::post('/webhooks/payments/{provider}', WebhookController::class);

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::post('/auth/logout', [AuthController::class, 'logout']);

        Route::prefix('admin')
            ->middleware('tenant.admin')
            ->group(function (): void {
                Route::get('/me', MeController::class);
                Route::get('/tenants/{tenant}', [TenantController::class, 'show'])->whereNumber('tenant');
                Route::post('/partner-tokens', [PartnerTokenController::class, 'store']);

                Route::get('/events', [AdminEventController::class, 'index']);
                Route::post('/events', [AdminEventController::class, 'store']);
                Route::get('/events/{event}', [AdminEventController::class, 'show'])->whereNumber('event');
                Route::patch('/events/{event}', [AdminEventController::class, 'update'])->whereNumber('event');
                Route::delete('/events/{event}', [AdminEventController::class, 'destroy'])->whereNumber('event');

                Route::get('/events/{event}/ticket-types', [AdminTicketTypeController::class, 'index'])->whereNumber('event');
                Route::post('/events/{event}/ticket-types', [AdminTicketTypeController::class, 'store'])->whereNumber('event');
                Route::patch('/events/{event}/ticket-types/{ticketType}', [AdminTicketTypeController::class, 'update'])
                    ->whereNumber(['event', 'ticketType']);
                Route::delete('/events/{event}/ticket-types/{ticketType}', [AdminTicketTypeController::class, 'destroy'])
                    ->whereNumber(['event', 'ticketType']);

                Route::get('/events/{event}/price-rules', [AdminPriceRuleController::class, 'index'])->whereNumber('event');
                Route::post('/events/{event}/price-rules', [AdminPriceRuleController::class, 'store'])->whereNumber('event');
                Route::patch('/events/{event}/price-rules/{priceRule}', [AdminPriceRuleController::class, 'update'])
                    ->whereNumber(['event', 'priceRule']);
                Route::delete('/events/{event}/price-rules/{priceRule}', [AdminPriceRuleController::class, 'destroy'])
                    ->whereNumber(['event', 'priceRule']);

                Route::get('/orders', [AdminOrderController::class, 'index']);
                Route::get('/orders/{order}', [AdminOrderController::class, 'show'])->whereNumber('order');
                Route::post('/orders/{order}/cancel', [AdminOrderController::class, 'cancel'])->whereNumber('order');
                Route::get('/sales-summary', AdminSalesSummaryController::class);
            });

        Route::prefix('partner')
            ->middleware(['tenant.partner', 'throttle:partner-api'])
            ->group(function (): void {
                Route::get('/ping', PingController::class)->middleware('ability:events:read');
                Route::get('/events', [PartnerEventController::class, 'index'])->middleware('ability:events:read');
                Route::get('/events/{event}/availability', [PartnerEventController::class, 'availability'])
                    ->whereNumber('event')
                    ->middleware('ability:events:read');
                Route::post('/orders', [PartnerOrderController::class, 'store'])->middleware('ability:orders:write');
                Route::get('/orders/{order}', [PartnerOrderController::class, 'show'])
                    ->whereNumber('order')
                    ->middleware('ability:orders:read');
                Route::post('/orders/{order}/payments', [PartnerPaymentController::class, 'store'])
                    ->whereNumber('order')
                    ->middleware('ability:orders:write');
            });
    });
});
