<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Bootstrappers;

use App\Domain\Tenancy\CurrentTenant;
use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Config\Repository as Config;

/** Cache, locks and rate limiters all go through the cache prefix, so they become tenant-bound. */
final class CacheBootstrapper implements TenantBootstrapper
{
    private ?string $original = null;

    public function __construct(private readonly Config $config, private readonly CacheManager $cache) {}

    public function bootstrap(CurrentTenant $tenant): void
    {
        $this->original ??= (string) $this->config->get('cache.prefix');
        $this->apply('t:'.$tenant->uuid.':');
    }

    public function reset(): void
    {
        if ($this->original !== null) {
            $this->apply($this->original);
            $this->original = null;
        }
    }

    private function apply(string $prefix): void
    {
        $this->config->set('cache.prefix', $prefix);
        foreach (array_keys((array) $this->config->get('cache.stores')) as $store) {
            if ($store === 'central') {
                continue; // shared on purpose: it must never see a tenant prefix
            }
            $this->config->set("cache.stores.{$store}.prefix", $prefix);
        }
        $this->cache->forgetDriver();
    }
}
