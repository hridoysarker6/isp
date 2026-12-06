<?php

declare(strict_types=1);

namespace App\Domain\Saas;

use RuntimeException;

final class ReadOnlyMode extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('This ISP account is read-only until the subscription is paid. Taking payments and reactivating customers still work.');
    }
}
