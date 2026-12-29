<?php

declare(strict_types=1);

use App\Http\Middleware\ResolveAdminTenant;
use App\Http\Middleware\ResolvePartnerTenant;
use App\Http\Responses\ProblemDetails;
use App\Modules\Ordering\Exceptions\EventNotAvailableException;
use App\Modules\Ordering\Exceptions\IdempotencyConflictException;
use App\Modules\Ordering\Exceptions\InsufficientStockException;
use App\Modules\Ordering\Exceptions\InvalidOrderLineException;
use App\Modules\Ordering\Exceptions\InvalidOrderTransitionException;
use App\Modules\Ordering\Exceptions\InvalidPromoCodeException;
use App\Modules\Ordering\Exceptions\TicketSalesClosedException;
use App\Modules\Payments\Exceptions\InvalidWebhookPayloadException;
use App\Modules\Payments\Exceptions\InvalidWebhookSignatureException;
use App\Modules\Payments\Exceptions\PaymentNotAllowedException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Exceptions\MissingAbilityException;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withCommands([
        __DIR__.'/../app/Modules/Ordering/Console',
        __DIR__.'/../app/Modules/Payments/Console',
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'tenant.admin' => ResolveAdminTenant::class,
            'tenant.partner' => ResolvePartnerTenant::class,
            'abilities' => CheckAbilities::class,
            'ability' => CheckForAnyAbility::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            static fn (Request $request): bool => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(static function (ValidationException $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            /** @var array<string, list<string>> $errors */
            $errors = $e->errors();

            return ProblemDetails::validation($errors);
        });

        $exceptions->render(static function (AuthenticationException $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return ProblemDetails::unauthorized($e->getMessage() ?: 'Authentication is required.');
        });

        $exceptions->render(static function (MissingAbilityException $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return ProblemDetails::forbidden('Token does not have the required ability.');
        });

        $exceptions->render(static function (AuthorizationException|AccessDeniedHttpException $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return ProblemDetails::forbidden($e->getMessage() ?: 'You do not have permission to perform this action.');
        });

        $exceptions->render(static function (ModelNotFoundException|NotFoundHttpException $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return ProblemDetails::notFound();
        });

        $exceptions->render(static function (ThrottleRequestsException $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            $headers = [];
            foreach ($e->getHeaders() as $name => $value) {
                $headers[(string) $name] = is_array($value) ? implode(', ', $value) : (string) $value;
            }

            return ProblemDetails::tooManyRequests($e->getMessage() ?: 'Too many requests.', $headers);
        });

        $exceptions->render(static function (InsufficientStockException|IdempotencyConflictException|InvalidOrderTransitionException $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return ProblemDetails::conflict($e->getMessage());
        });

        $exceptions->render(static function (InvalidWebhookSignatureException $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return ProblemDetails::unauthorized($e->getMessage());
        });

        $exceptions->render(static function (InvalidWebhookPayloadException $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return ProblemDetails::badRequest($e->getMessage());
        });

        $exceptions->render(static function (EventNotAvailableException|TicketSalesClosedException|InvalidOrderLineException|InvalidPromoCodeException|PaymentNotAllowedException $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return ProblemDetails::make(422, 'Unprocessable Content', $e->getMessage());
        });

        $exceptions->render(static function (HttpExceptionInterface $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return ProblemDetails::make(
                status: $e->getStatusCode(),
                title: Response::$statusTexts[$e->getStatusCode()] ?? 'Error',
                detail: $e->getMessage() ?: null,
            );
        });
    })->create();
