<?php

declare(strict_types=1);

namespace App\Domain\Events;

use Illuminate\Support\Str;

/** Request/job-wide correlation id; stamped on every event and log line. */
final class CorrelationContext
{
    private ?string $id = null;

    public function id(): string
    {
        return $this->id ??= (string) Str::ulid();
    }

    public function set(string $id): void
    {
        $this->id = $id;
    }
}
