<?php

declare(strict_types=1);

namespace App\Domain\Sms;

use App\Domain\Events\ConsumerRegistry;
use Illuminate\Support\ServiceProvider;

final class SmsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SmsGateway::class, HttpSmsGateway::class);
        $this->callAfterResolving(ConsumerRegistry::class, function (ConsumerRegistry $registry): void {
            $registry->register($this->app->make(SmsEventConsumer::class));
        });
    }
}
