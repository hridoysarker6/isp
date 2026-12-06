<?php

declare(strict_types=1);

namespace App\Domain\Service;

use App\Domain\Events\ConsumerRegistry;
use Illuminate\Support\ServiceProvider;

final class ServiceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->callAfterResolving(ConsumerRegistry::class, function (ConsumerRegistry $registry): void {
            $registry->register($this->app->make(ServiceEventConsumer::class));
        });
    }
}
