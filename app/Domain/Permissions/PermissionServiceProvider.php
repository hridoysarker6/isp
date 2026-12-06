<?php

declare(strict_types=1);

namespace App\Domain\Permissions;

use App\Domain\Auth\TenantUser;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class PermissionServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach ([StepUp::class, PermissionResolver::class, Authorizer::class, AuditLogger::class, ApprovalService::class, RoleAdministration::class, PermissionSync::class, ScopedQuery::class, FieldMask::class] as $class) {
            $this->app->singleton($class);
        }
    }

    public function boot(): void
    {
        // `Gate::allows('users.manage')`, `@can`, and policies all speak the permission codes of docs/13.
        // This answers "may this person ever do it" (for hiding buttons); the service still enforces on every write.
        Gate::before(function (mixed $user, string $ability): ?bool {
            if (! $user instanceof TenantUser || ! PermissionMatrix::exists($ability)) {
                return null;
            }

            return $this->app->make(PermissionResolver::class)->check((int) $user->getAuthIdentifier(), $ability, readOnly: true)->allowed();
        });
    }
}
