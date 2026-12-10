<?php

declare(strict_types=1);

namespace App\Domain\Platform;

use App\Domain\Platform\Http\ImpersonationGuard;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

final class PlatformServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->commands([CreatePlatformUserCommand::class, PurgeDueCommand::class]);
    }

    public function boot(): void
    {
        $this->app->make(Router::class)->aliasMiddleware('impersonation.guard', ImpersonationGuard::class);
    }
}
