<?php

declare(strict_types=1);

use App\Domain\Network\RouterTunnels;
use App\Domain\Operations\QueueHeartbeatJob;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// The scheduler only fans work out per ISP; nothing here reads tenant data itself (docs/03).
Schedule::job(new QueueHeartbeatJob)->everyMinute(); // read by live:check
Schedule::command('events:sweep')->everyMinute()->withoutOverlapping();
Schedule::command('tenants:run approvals.expire')->hourly();
Schedule::command('tenants:run ledger.verify')->dailyAt('02:30');
Schedule::command('tenants:run events.prune')->dailyAt('03:10');
Schedule::command('tenants:run idempotency.prune')->dailyAt('03:20');
Schedule::command('tenants:run network.dispatch')->everyMinute()->withoutOverlapping();
Schedule::command('tenants:run network.sessions')->everyTwoMinutes()->withoutOverlapping();
Schedule::command('tenants:run network.olt')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('tenants:run network.reconcile')->dailyAt('04:00');
Schedule::command('tenants:run billing.recognize')->dailyAt('00:30');
Schedule::command('tenants:run billing.invoices')->dailyAt('02:00');
Schedule::command('tenants:run billing.latefees')->dailyAt('03:30');
Schedule::command('tenants:run sms.reminders')->dailyAt('10:00');
Schedule::command('tenants:run service.resume')->dailyAt('00:05');
Schedule::command('tenants:run service.promises')->dailyAt('00:10');
Schedule::command('tenants:run service.packages')->dailyAt('00:20');
Schedule::command('tenants:run service.due')->dailyAt('10:00');
Schedule::command('tenants:run service.expiry')->dailyAt('10:05');
Schedule::command('tenants:run sms.deliver')->everyMinute()->withoutOverlapping();
Schedule::command('tenants:run payments.intents')->everyFiveMinutes()->withoutOverlapping();
Schedule::call(fn () => app(RouterTunnels::class)->markStale())->name('tunnels.stale')->everyMinute();
Schedule::command('saas:evaluate')->dailyAt('00:10');
Schedule::command('saas:snapshot')->dailyAt('23:50');
Schedule::command('tenant:backup')->dailyAt('01:30')->withoutOverlapping();

Artisan::command('demo:seed {--fresh : rebuild the four demo ISPs}', function () {
    if (! app()->environment('local', 'testing')) {
        $this->error('demo:seed writes fake ISPs with the password "password". It only runs in the local or testing environment (APP_ENV='.app()->environment().').');

        return 1;
    }
    $seeder = app(DemoSeeder::class)->setContainer(app())->setCommand($this);
    $seeder->fresh = (bool) $this->option('fresh');
    $seeder->__invoke();
})->purpose('Demo data for a developer machine; every password becomes "password"');
