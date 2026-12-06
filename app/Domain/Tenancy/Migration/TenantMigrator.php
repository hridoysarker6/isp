<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Migration;

use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;

final class TenantMigrator
{
    public function __construct(private readonly TenantContext $context) {}

    public function migrate(Tenant $tenant): void
    {
        $this->context->run($tenant->toCurrent(), function (): void {
            $code = Artisan::call('migrate', [
                '--database' => 'tenant',
                '--path' => 'database/migrations/tenant',
                '--force' => true,
            ]);
            if ($code !== 0) {
                throw new \RuntimeException('Tenant migration failed: '.Artisan::output());
            }
        });

        $latest = collect(glob(database_path('migrations/tenant/*.php')) ?: [])->map(fn (string $path): string => basename($path))->sort()->last();
        $tenant->forceFill(['schema_version' => $latest === null ? null : mb_substr((string) $latest, 0, 30)])->save();
    }
}
