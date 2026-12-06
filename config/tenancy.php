<?php

declare(strict_types=1);

return [
    // Tenant subdomains are {slug}.{base_domain}.
    'base_domain' => env('TENANCY_BASE_DOMAIN', 'isp.test'),

    // Host part of MySQL accounts created for tenants.
    'db_user_host' => env('TENANCY_DB_USER_HOST', '%'),
];
