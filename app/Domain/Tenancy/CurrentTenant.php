<?php

declare(strict_types=1);

namespace App\Domain\Tenancy;

/** Immutable snapshot of the tenant a request/job runs for. */
final readonly class CurrentTenant
{
    public function __construct(
        public int $id,
        public string $uuid,
        public string $slug,
        public string $status,
        public string $operatingMode,
        public string $dbHost,
        public int $dbPort,
        public string $dbName,
        public string $dbUser,
        public string $dbPassword,
    ) {}
}
