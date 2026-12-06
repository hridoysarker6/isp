<?php

declare(strict_types=1);

namespace Tests\Isolation\Fixtures;

use App\Domain\Events\Dto\EventEnvelope;
use App\Domain\Events\EventConsumer;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class CountingConsumer implements EventConsumer
{
    /** @var list<string> */
    public static array $seen = [];

    public static bool $fail = false;

    public function name(): string
    {
        return 'test.counter';
    }

    public function handles(): array
    {
        return ['CustomerCreated'];
    }

    public function handle(EventEnvelope $event): void
    {
        DB::connection('tenant')->table('users')->where('id', 0)->count(); // proves tenant context is active
        if (self::$fail) {
            throw new RuntimeException('consumer failed');
        }
        self::$seen[] = $event->id;
    }
}
