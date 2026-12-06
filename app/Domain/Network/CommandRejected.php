<?php

declare(strict_types=1);

namespace App\Domain\Network;

/** The router answered and said no. Retrying the same command will not change that, so it goes straight to "dead". */
final class CommandRejected extends \RuntimeException {}
