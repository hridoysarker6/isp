<?php

declare(strict_types=1);

namespace App\Domain\Payments\Gateways;

use App\Domain\Permissions\PermissionException;
use Illuminate\Http\Request;

/**
 * Nagad's checkout signs and encrypts every call with the merchant's own keys and needs the merchant agreement to test.
 * Keys can be saved today; charging through Nagad waits for that agreement, so it is not offered to customers yet.
 */
final class NagadAdapter implements GatewayAdapter
{
    public function code(): string
    {
        return 'nagad';
    }

    public function supportsCheckout(): bool
    {
        return false;
    }

    public function create(array $creds, string $mode, array $intent): array
    {
        throw new PermissionException('Nagad checkout is not available yet.');
    }

    public function verify(array $creds, string $mode, array $intent, array $hint): array
    {
        throw new PermissionException('Nagad checkout is not available yet.');
    }

    public function event(Request $request): ?array
    {
        return null;
    }
}
