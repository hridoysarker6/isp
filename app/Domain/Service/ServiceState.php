<?php

declare(strict_types=1);

namespace App\Domain\Service;

use Carbon\CarbonImmutable;

/** What the line should be right now, why, and when that will next change on its own (docs/12 §২.৩). */
final readonly class ServiceState
{
    /**
     * @param  list<string>  $reasons  reason codes of the holds that count right now
     * @param  bool  $noop  true when no command may be sent at all (migration hold, pending or terminated line)
     */
    public function __construct(
        public string $level,
        public array $reasons,
        public ?CarbonImmutable $nextChangeAt,
        public bool $noop = false,
    ) {}
}
