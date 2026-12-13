<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Provisioning;

/** Admin account for a new tenant. The password is already hashed. */
final readonly class ProvisioningInput
{
    public function __construct(
        public string $adminName,
        public string $adminEmail,
        public string $adminPasswordHash,
        public ?string $adminPhone = null,
    ) {}
}
