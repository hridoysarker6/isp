<?php

declare(strict_types=1);

namespace App\Domain\Saas;

use App\Domain\Saas\Http\EnforceReadOnly;
use App\Domain\Saas\Http\RequireFeature;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

final class SaasServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->commands([EvaluateSubscriptionsCommand::class, SnapshotUsageCommand::class]);
    }

    public function boot(): void
    {
        $router = $this->app->make(Router::class);
        $router->aliasMiddleware('readonly.guard', EnforceReadOnly::class);
        $router->aliasMiddleware('feature', RequireFeature::class);
    }
}
