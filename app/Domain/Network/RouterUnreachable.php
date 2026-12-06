<?php

declare(strict_types=1);

namespace App\Domain\Network;

/** Network-level failure: timeout, refused, tunnel down, bad login. Retried, and counted by the circuit breaker. */
final class RouterUnreachable extends \RuntimeException {}
