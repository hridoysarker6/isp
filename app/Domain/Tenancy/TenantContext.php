<?php

declare(strict_types=1);

namespace App\Domain\Tenancy;

use App\Domain\Tenancy\Bootstrappers\TenantBootstrapper;
use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Holds the current tenant. Switching it runs every bootstrapper; leaving it
 * resets them in reverse order. See ADR-0002.
 */
final class TenantContext
{
    private ?CurrentTenant $current = null;

    /** @param  list<TenantBootstrapper>  $bootstrappers */
    public function __construct(private readonly array $bootstrappers) {}

    public function has(): bool
    {
        return $this->current !== null;
    }

    public function current(): CurrentTenant
    {
        return $this->current ?? throw new NoTenantContext;
    }

    public function currentOrNull(): ?CurrentTenant
    {
        return $this->current;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function run(CurrentTenant $tenant, Closure $callback): mixed
    {
        $previous = $this->current;
        $this->switchTo($tenant);

        try {
            return $callback();
        } finally {
            $this->switchTo($previous);
        }
    }

    /** Run without any tenant (central work from inside a tenant context). */
    public function runCentral(Closure $callback): mixed
    {
        $previous = $this->current;
        $this->switchTo(null);

        try {
            return $callback();
        } finally {
            $this->switchTo($previous);
        }
    }

    /** For callers that cannot use a closure (queue events). Prefer run(). */
    public function switchTo(?CurrentTenant $tenant): void
    {
        // Same tenant: nothing to rebuild. Purging the connection here would silently drop an open transaction.
        if ($this->current?->uuid === $tenant?->uuid) {
            return;
        }

        if ($this->current !== null && DB::connection('tenant')->transactionLevel() > 0) {
            throw new LogicException('Cannot switch tenant inside an open tenant DB transaction.');
        }

        foreach (array_reverse($this->bootstrappers) as $bootstrapper) {
            $bootstrapper->reset();
        }
        $this->current = null;

        if ($tenant === null) {
            return;
        }

        $this->current = $tenant;
        foreach ($this->bootstrappers as $bootstrapper) {
            $bootstrapper->bootstrap($tenant);
        }
    }
}
