<?php

declare(strict_types=1);

namespace App\Domain\Platform;

use RuntimeException;

/** A refusal the admin screen shows as a plain message. */
final class LifecycleException extends RuntimeException {}
