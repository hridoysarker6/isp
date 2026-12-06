<?php

declare(strict_types=1);

namespace App\Domain\Permissions;

use Illuminate\Support\ServiceProvider;

final class PermissionServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach ([StepUp::class, PermissionResolver::class, Authorizer::class, AuditLogger::class, ApprovalService::class, RoleAdministration::class, PermissionSync::class] as $class) {
            $this->app->singleton($class);
        }
    }
}
