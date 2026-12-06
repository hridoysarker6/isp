<?php

declare(strict_types=1);

namespace App\Domain\Saas;

use RuntimeException;

/** The ISP's plan allows no more of something (staff, routers, SMS). */
final class LimitReached extends RuntimeException
{
    public function __construct(public readonly string $limit, int $max)
    {
        parent::__construct("Your plan allows at most {$max} {$limit}. Upgrade the plan to add more.");
    }
}
