<?php

declare(strict_types=1);

namespace App\Domain\Migration;

/** A problem with the uploaded file or the requested step; the message is safe to show. */
final class MigrationException extends \RuntimeException {}
