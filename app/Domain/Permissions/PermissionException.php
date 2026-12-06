<?php

declare(strict_types=1);

namespace App\Domain\Permissions;

use RuntimeException;

/** A rule of docs/13 was broken (self-grant, last owner, requester = approver...). */
final class PermissionException extends RuntimeException {}
