<?php

declare(strict_types=1);

namespace App\Domain\Events;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

final class EventsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach ([EventCatalog::class, ConsumerRegistry::class, CorrelationContext::class] as $class) {
            $this->app->singleton($class);
        }

        $this->app->afterResolving(EventCatalog::class, function (EventCatalog $catalog): void {
            // Core events registered here; each module adds its own when it is built (docs/14 §8.3).
            $catalog->register('CustomerCreated', ['customer_id' => 'int', 'reseller_id' => 'int?', 'pop_id' => 'int?']);
            $catalog->register('InvoiceIssued', ['invoice_id' => 'int', 'customer_id' => 'int', 'total_minor' => 'int', 'due_date' => 'string', 'wallet_applied_minor' => 'int']);
            $catalog->register('PaymentReversed', ['payment_id' => 'int']);
            $catalog->register('PaymentCompleted', ['payment_id' => 'int', 'customer_id' => 'int', 'amount_minor' => 'int', 'wallet_minor' => 'int']);
            $catalog->register('RefundIssued', ['payment_id' => 'int', 'amount_minor' => 'int']);
            $catalog->register('RechargeApplied', ['connection_id' => 'int', 'period_end' => 'string', 'total_minor' => 'int']);
            $catalog->register('ConnectionTerminated', ['connection_id' => 'int']);
            foreach (['OnuOffline', 'OnuRecovered', 'OnuWeakSignal'] as $onuEvent) {
                $catalog->register($onuEvent, ['onu_id' => 'int', 'olt_id' => 'int', 'rx_centi_dbm' => 'int?']);
            }
            $catalog->register('ResellerFundsLow', ['reseller_id' => 'int', 'balance_minor' => 'int']);
        });
    }

    public function boot(): void
    {
        $this->commands([SweepEventsCommand::class]);

        // Safety net: events whose after-commit hint was lost (Redis down, crash) are picked up here.
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('events:sweep')->everyMinute()->withoutOverlapping();
        });
    }
}
