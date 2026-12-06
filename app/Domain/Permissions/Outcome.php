<?php

declare(strict_types=1);

namespace App\Domain\Permissions;

enum Outcome: string
{
    case Allow = 'allow';
    case Deny = 'deny';
    case NeedsApproval = 'needs_approval';
    case NeedsStepUp = 'needs_step_up';
}
