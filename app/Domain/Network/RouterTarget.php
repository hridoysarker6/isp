<?php

declare(strict_types=1);

namespace App\Domain\Network;

/** What a driver needs to reach one router. The password lives only in this object, never in a log. */
final class RouterTarget
{
    public function __construct(
        public readonly int $id,
        public readonly string $type,
        public readonly string $host,
        public readonly int $port,
        public readonly bool $useSsl,
        public readonly string $user,
        #[\SensitiveParameter] public readonly string $password,
    ) {}

    public function __debugInfo(): array
    {
        return ['id' => $this->id, 'type' => $this->type, 'host' => $this->host, 'port' => $this->port];
    }
}
