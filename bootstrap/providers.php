<?php

declare(strict_types=1);

use App\Domain\Api\ApiServiceProvider;
use App\Domain\Encryption\EncryptionServiceProvider;
use App\Domain\Events\EventsServiceProvider;
use App\Domain\Operations\OperationsServiceProvider;
use App\Domain\Permissions\PermissionServiceProvider;
use App\Domain\Platform\PlatformServiceProvider;
use App\Domain\Saas\SaasServiceProvider;
use App\Domain\Service\ServiceServiceProvider;
use App\Domain\Settings\SettingsServiceProvider;
use App\Domain\Sms\SmsServiceProvider;
use App\Domain\Tenancy\TenancyServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    TenancyServiceProvider::class,
    EncryptionServiceProvider::class,
    EventsServiceProvider::class,
    SettingsServiceProvider::class,
    PermissionServiceProvider::class,
    ApiServiceProvider::class,
    SaasServiceProvider::class,
    PlatformServiceProvider::class,
    OperationsServiceProvider::class,
    SmsServiceProvider::class,
    ServiceServiceProvider::class,
];
