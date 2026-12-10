<?php

declare(strict_types=1);

return [
    // Tenant subdomains are {slug}.{base_domain}.
    'base_domain' => env('TENANCY_BASE_DOMAIN', 'isp.test'),

    // Our own admin lives on this host; every other host must belong to an ISP.
    'central_host' => env('CENTRAL_HOST', 'admin.isp.test'),

    // Host part of MySQL accounts created for tenants.
    'db_user_host' => env('TENANCY_DB_USER_HOST', '%'),

    // Days a closed (terminated) ISP's data is kept before the platform owner may delete it for good.
    // Never below 365: that is the proposed IP-log retention (docs/15 §খ.১); the accounting-records period still needs legal sign-off.
    'retention_days' => (int) env('TENANCY_RETENTION_DAYS', 365),

    // Master keys that wrap tenant data keys: "id:base64key,id2:base64key" (32 raw bytes each).
    // Production keeps these in KMS/a secret store, never in the database.
    'master_keys' => env('TENANT_MASTER_KEYS', ''),
    'active_master_key' => env('TENANT_ACTIVE_MASTER_KEY', ''),

    // Folder with the mysql and mysqldump programs; empty means "found on PATH" (Linux servers, CI).
    'mysql_bin_dir' => env('MYSQL_BIN_DIR', ''),

    // Our VPN concentrator, as routers see it. The platform-wide tunnel address plan lives in this /16.
    'concentrator' => [
        'endpoint' => env('VPN_CONCENTRATOR_ENDPOINT', 'vpn.isp.test:13231'),
        'public_key' => env('VPN_CONCENTRATOR_PUBLIC_KEY', ''),
        'address' => env('VPN_CONCENTRATOR_ADDRESS', '10.200.0.1'),
        'network_prefix' => '10.200',
    ],
];
