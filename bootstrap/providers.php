<?php

declare(strict_types=1);

use App\Domain\Encryption\EncryptionServiceProvider;
use App\Domain\Events\EventsServiceProvider;
use App\Domain\Permissions\PermissionServiceProvider;
use App\Domain\Settings\SettingsServiceProvider;
use App\Domain\Tenancy\TenancyServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    TenancyServiceProvider::class,
    EncryptionServiceProvider::class,
    EventsServiceProvider::class,
    SettingsServiceProvider::class,
    PermissionServiceProvider::class,
];
