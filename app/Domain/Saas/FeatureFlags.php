<?php

declare(strict_types=1);

namespace App\Domain\Saas;

use App\Domain\Tenancy\TenantContext;

/** A module is on when the ISP's plan lists it. An ISP without a subscription (dev, demo) has everything. */
final class FeatureFlags
{
    public function __construct(private readonly TenantContext $context) {}

    public function enabled(string $feature): bool
    {
        $sub = SaasSubscription::query()->with('plan')->where('tenant_id', $this->context->current()->id)->first();
        if ($sub === null) {
            return true;
        }
        $features = $sub->plan->features ?? null;

        return $features === null || in_array($feature, $features, true);
    }
}
