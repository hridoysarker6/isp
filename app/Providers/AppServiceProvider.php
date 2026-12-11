<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Network\Drivers\MikroTikDriver;
use App\Domain\Network\NetworkDriver;
use App\Domain\Network\Snmp\SnmpClient;
use App\Domain\Network\Snmp\UdpSnmpClient;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(NetworkDriver::class, MikroTikDriver::class);
        $this->app->singleton(SnmpClient::class, UdpSnmpClient::class);
        $this->app->singleton(ClockInterface::class, fn (): ClockInterface => new NativeClock('UTC'));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Password::defaults(fn (): Password => Password::min(8)->max(100));
    }
}
