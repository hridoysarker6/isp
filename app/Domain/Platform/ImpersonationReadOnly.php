<?php

declare(strict_types=1);

namespace App\Domain\Platform;

use RuntimeException;

final class ImpersonationReadOnly extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('You are viewing this ISP as platform support. Nothing can be changed in this mode.');
    }
}
