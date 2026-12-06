<?php

declare(strict_types=1);

namespace App\Domain\Api;

use App\Domain\Api\Http\CorrelationId;
use App\Domain\Api\Http\Idempotent;
use App\Domain\Settings\SettingsResolver;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

final class ApiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ProblemRenderer::class);
        $this->commands([OpenApiCommand::class]);
    }

    public function boot(): void
    {
        $router = $this->app->make(Router::class);
        $router->aliasMiddleware('idempotent', Idempotent::class);
        $router->aliasMiddleware('correlation', CorrelationId::class);

        // Per tenant and user (or IP for guests), so one noisy ISP never slows another.
        RateLimiter::for('staff-api', function (Request $request): Limit {
            $context = $this->app->make(TenantContext::class);
            $tenant = $context->has() ? $context->current()->uuid : 'none';
            $perMinute = $context->has() ? $this->app->make(SettingsResolver::class)->int('api.rate_limit_per_min') : 60;

            return Limit::perMinute($perMinute)->by($tenant.'|'.($request->user()?->getAuthIdentifier() ?? $request->ip()));
        });
    }
}
