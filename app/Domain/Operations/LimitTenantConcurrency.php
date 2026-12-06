<?php

declare(strict_types=1);

namespace App\Domain\Operations;

use App\Domain\Tenancy\TenantContext;
use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Job middleware: at most N jobs of one ISP run at the same time, so one busy ISP cannot take every
 * worker. Extra jobs go back to the queue for a few seconds.
 */
final class LimitTenantConcurrency
{
    public function __construct(private readonly int $max = 3, private readonly int $retryAfter = 10) {}

    public function handle(object $job, Closure $next): void
    {
        $context = app(TenantContext::class);
        if (! $context->has()) {
            $next($job);

            return;
        }
        $key = 'tenant-running:'.$context->current()->uuid;
        Cache::add($key, 0, 3600);
        $running = (int) Cache::increment($key);

        try {
            if ($running > $this->max) {
                if (method_exists($job, 'release')) {
                    $job->release($this->retryAfter);
                }

                return;
            }
            $next($job);
        } finally {
            Cache::decrement($key);
        }
    }
}
