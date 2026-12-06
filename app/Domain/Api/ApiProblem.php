<?php

declare(strict_types=1);

namespace App\Domain\Api;

use RuntimeException;

/** A domain error with a stable machine code, rendered as RFC 7807 (docs/14 §২.৪). */
final class ApiProblem extends RuntimeException
{
    /** @param array<string, list<string>> $errors */
    public function __construct(
        public readonly int $status,
        public readonly string $problemCode,
        string $title,
        public readonly ?string $detail = null,
        public readonly array $errors = [],
    ) {
        parent::__construct($title);
    }
}
