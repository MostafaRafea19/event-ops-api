<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Responses\ProblemDetails;
use App\Models\User;
use App\Modules\Catalog\Pricing\PricingCalculator;
use App\Modules\Integration\Contracts\MessagePublisher;
use App\Modules\Integration\Publishers\RabbitMqPublisher;
use App\Modules\Payments\Contracts\PaymentGateway;
use App\Modules\Payments\Gateways\FakeGateway;
use App\Modules\Tenancy\Models\PersonalAccessToken;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Policies\TenantPolicy;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(TenantContext::class);
        $this->app->singleton(PricingCalculator::class, static fn (): PricingCalculator => PricingCalculator::default());
        $this->app->singleton(PaymentGateway::class, static function (): PaymentGateway {
            $rawSecret = config('payments.webhook_secret');
            $secret = is_string($rawSecret) ? $rawSecret : '';
            $tolerance = (int) config('payments.webhook_tolerance_seconds', 300);

            return new FakeGateway($secret, $tolerance);
        });
        $this->app->singleton(MessagePublisher::class, static function (): MessagePublisher {
            $host = config('outbox.rabbitmq.host', 'rabbitmq');
            $port = config('outbox.rabbitmq.port', 5672);
            $user = config('outbox.rabbitmq.user', 'guest');
            $password = config('outbox.rabbitmq.password', 'guest');
            $vhost = config('outbox.rabbitmq.vhost', '/');
            $exchange = config('outbox.rabbitmq.exchange', 'event_ops.events');
            $timeout = config('outbox.rabbitmq.confirm_timeout_seconds', 5.0);
            $useTls = (bool) config('outbox.rabbitmq.tls', false);
            $tlsVerifyPeer = (bool) config('outbox.rabbitmq.tls_verify_peer', true);

            return new RabbitMqPublisher(
                host: is_string($host) ? $host : 'rabbitmq',
                port: is_numeric($port) ? (int) $port : 5672,
                user: is_string($user) ? $user : 'guest',
                password: is_string($password) ? $password : 'guest',
                vhost: is_string($vhost) ? $vhost : '/',
                exchange: is_string($exchange) ? $exchange : 'event_ops.events',
                confirmTimeoutSeconds: is_numeric($timeout) ? (float) $timeout : 5.0,
                useTls: $useTls,
                tlsVerifyPeer: $tlsVerifyPeer,
            );
        });
    }

    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());

        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        Gate::policy(Tenant::class, TenantPolicy::class);

        RateLimiter::for('auth-login', static function (Request $request): Limit {
            $email = $request->input('email');
            $normalizedEmail = is_string($email) ? strtolower(trim($email)) : 'unknown';
            $key = 'auth-login:'.$normalizedEmail.'|'.($request->ip() ?? 'unknown');

            return Limit::perMinute(10)
                ->by($key)
                ->response(static function (Request $request, array $headers) {
                    $normalizedHeaders = [];
                    foreach ($headers as $name => $value) {
                        $normalizedHeaders[(string) $name] = is_array($value) ? implode(', ', $value) : (string) $value;
                    }

                    return ProblemDetails::tooManyRequests(
                        'Too many login attempts. Please try again later.',
                        $normalizedHeaders,
                    );
                });
        });

        RateLimiter::for('partner-api', static function (Request $request): Limit {
            $user = $request->user();
            $token = $user instanceof User ? $user->currentAccessToken() : null;

            $limitPerMinute = ($token instanceof PersonalAccessToken && $token->rate_limit_per_minute !== null)
                ? $token->rate_limit_per_minute
                : 60;

            $key = $token instanceof PersonalAccessToken
                ? 'partner-token:'.$token->id
                : 'partner-ip:'.($request->ip() ?? 'unknown');

            return Limit::perMinute($limitPerMinute)
                ->by($key)
                ->response(static function (Request $request, array $headers) {
                    $normalizedHeaders = [];
                    foreach ($headers as $name => $value) {
                        $normalizedHeaders[(string) $name] = is_array($value) ? implode(', ', $value) : (string) $value;
                    }

                    return ProblemDetails::tooManyRequests(
                        'Rate limit exceeded for this partner token.',
                        $normalizedHeaders,
                    );
                });
        });
    }
}
