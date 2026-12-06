<?php

declare(strict_types=1);

namespace App\Domain\Saas;

use App\Domain\Tenancy\TenantContext;

/** What the current ISP's plan allows. No subscription (e.g. a dev tenant) means no limits. */
final class Entitlements
{
    public function __construct(private readonly TenantContext $context) {}

    public function limit(string $key): ?int
    {
        $sub = SaasSubscription::query()->with('plan')->where('tenant_id', $this->context->current()->id)->first();
        $value = $sub?->plan->limits[$key] ?? null;

        return $value === null ? null : (int) $value;
    }

    public function ensureRoom(string $key, int $currentCount): void
    {
        $max = $this->limit($key);
        if ($max !== null && $currentCount >= $max) {
            throw new LimitReached($key, $max);
        }
    }
}
