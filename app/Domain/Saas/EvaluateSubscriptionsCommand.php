<?php

declare(strict_types=1);

namespace App\Domain\Saas;

use Illuminate\Console\Command;

final class EvaluateSubscriptionsCommand extends Command
{
    protected $signature = 'saas:evaluate';

    protected $description = 'Move SaaS subscriptions through trial, past due and read-only by the calendar';

    public function handle(SubscriptionService $service): int
    {
        $this->info('Subscriptions changed: '.$service->evaluateAll());

        return self::SUCCESS;
    }
}
