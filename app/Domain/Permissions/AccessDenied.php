<?php

declare(strict_types=1);

namespace App\Domain\Permissions;

use RuntimeException;

final class AccessDenied extends RuntimeException
{
    public function __construct(public readonly string $permission, public readonly Decision $decision)
    {
        parent::__construct("Access to {$permission}: {$decision->outcome->value}".($decision->reason !== '' ? " ({$decision->reason})" : ''));
    }
}
