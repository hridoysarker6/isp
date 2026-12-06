<?php

declare(strict_types=1);

namespace App\Domain\Network;

final class ProbeResult
{
    public function __construct(public readonly string $version, public readonly string $identity) {}
}
