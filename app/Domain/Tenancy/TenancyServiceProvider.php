<?php

declare(strict_types=1);

namespace App\Domain\Tenancy;

use App\Domain\Tenancy\Bootstrappers\CacheBootstrapper;
use App\Domain\Tenancy\Bootstrappers\DatabaseBootstrapper;
use App\Domain\Tenancy\Bootstrappers\LogBootstrapper;
use App\Domain\Tenancy\Bootstrappers\StorageBootstrapper;
use App\Domain\Tenancy\Http\IdentifyTenant;
use App\Domain\Tenancy\Http\SetTenantLocale;
use App\Domain\Tenancy\Migration\MigrateTenantsCommand;
use App\Domain\Tenancy\Provisioning\CreateTenantCommand;
use App\Domain\Tenancy\Provisioning\Steps\Activate;
use App\Domain\Tenancy\Provisioning\Steps\CreateAdmin;
use App\Domain\Tenancy\Provisioning\Steps\CreateDatabase;
use App\Domain\Tenancy\Provisioning\Steps\CreateDataKey;
use App\Domain\Tenancy\Provisioning\Steps\FinishApplication;
use App\Domain\Tenancy\Provisioning\Steps\MigrateDatabase;
use App\Domain\Tenancy\Provisioning\Steps\SeedDatabase;
use App\Domain\Tenancy\Provisioning\TenantProvisioner;
use App\Domain\Tenancy\Queue\TenantQueue;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;

final class TenancyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TenantContext::class, fn ($app) => new TenantContext([
            $app->make(DatabaseBootstrapper::class),
            $app->make(CacheBootstrapper::class),
            $app->make(StorageBootstrapper::class),
            $app->make(LogBootstrapper::class),
        ]));
        foreach ([DatabaseBootstrapper::class, CacheBootstrapper::class, StorageBootstrapper::class, LogBootstrapper::class, TenantQueue::class] as $class) {
            $this->app->singleton($class);
        }

        $this->app->singleton(TenantProvisioner::class, fn ($app) => new TenantProvisioner([
            $app->make(CreateDatabase::class),
            $app->make(MigrateDatabase::class),
            $app->make(SeedDatabase::class),
            $app->make(CreateDataKey::class),
            $app->make(CreateAdmin::class),
            $app->make(Activate::class),
            $app->make(FinishApplication::class),
        ]));
    }

    public function boot(): void
    {
        $this->mergeConfigFrom(config_path('tenancy.php'), 'tenancy');
        $this->commands([MigrateTenantsCommand::class, CreateTenantCommand::class]);
        $this->loadMigrationsFrom(database_path('migrations/central'));
        $this->app->make(Router::class)->aliasMiddleware('tenant', IdentifyTenant::class);
        $this->app->make(Router::class)->aliasMiddleware('tenant.locale', SetTenantLocale::class);
        $this->app->make(TenantQueue::class)->register();

        // Fail closed: the tenant connection cannot even be built without a context.
        DB::extend('tenant_mysql', function (array $config, string $name): Connection {
            if (! $this->app->make(TenantContext::class)->has()) {
                throw new NoTenantContext;
            }

            return $this->app->make(ConnectionFactory::class)->make([...$config, 'driver' => 'mysql'], $name);
        });
    }
}
