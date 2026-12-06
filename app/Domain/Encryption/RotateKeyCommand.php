<?php

declare(strict_types=1);

namespace App\Domain\Encryption;

use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Command;

final class RotateKeyCommand extends Command
{
    protected $signature = 'tenants:rotate-key {slug : tenant slug} {--rewrap : only re-wrap all data keys with the active master key}';

    protected $description = 'Rotate a tenant data key and re-encrypt its data in the background (or re-wrap keys after a master key change)';

    public function handle(DataKeyService $keys, TenantContext $context): int
    {
        if ($this->option('rewrap')) {
            $this->info('re-wrapped '.$keys->rewrapAll().' data key(s)');

            return self::SUCCESS;
        }

        $tenant = Tenant::query()->where('slug', (string) $this->argument('slug'))->first();
        if ($tenant === null) {
            $this->error('No such tenant.');

            return self::FAILURE;
        }
        $version = $keys->rotate($tenant);
        $context->run($tenant->toCurrent(), fn () => ReencryptTenantJob::dispatch());
        $this->info("{$tenant->slug}: active data key is now version {$version}; re-encryption queued");

        return self::SUCCESS;
    }
}
