<?php

declare(strict_types=1);

namespace App\Domain\Payments\Gateways;

use App\Domain\Permissions\PermissionException;

final class GatewayAdapters
{
    public function for(string $provider): GatewayAdapter
    {
        return match ($provider) {
            'bkash' => new BkashAdapter,
            'sslcommerz' => new SslcommerzAdapter,
            'nagad' => new NagadAdapter,
            default => throw new PermissionException('Unknown payment provider.'),
        };
    }

    /** @return list<string> the providers a customer can be sent to */
    public function checkoutProviders(): array
    {
        return array_values(array_filter(array_keys(GatewayCatalog::providers()), fn (string $p): bool => $this->for($p)->supportsCheckout()));
    }
}
