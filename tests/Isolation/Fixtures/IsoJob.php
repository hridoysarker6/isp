<?php

declare(strict_types=1);

namespace Tests\Isolation\Fixtures;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class IsoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public static ?string $seen = null;

    public function __construct(public IsoNote $note) {}

    public function handle(): void
    {
        self::$seen = $this->note->body;
    }
}
