<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Responses\ProblemDetails;
use App\Models\User;
use App\Modules\Catalog\Pricing\PricingCalculator;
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
            /** @var string $secret */
            $secret = config('payments.webhook_secret', '');
            /** @var int $tolerance */
            $tolerance = (int) config('payments.webhook_tolerance_seconds', 300);

            return new FakeGateway($secret, $tolerance);
        });
    }

    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());

        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        Gate::policy(Tenant::class, TenantPolicy::class);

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
