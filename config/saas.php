<?php

declare(strict_types=1);

return [
    'trial_days' => (int) env('SAAS_TRIAL_DAYS', 14),
    // Days after the paid period ends before an ISP goes read-only (docs/09 saas.grace_days_before_readonly).
    'grace_days' => (int) env('SAAS_GRACE_DAYS', 7),

    // In read-only mode these still work. Money entry and reactivation are never blocked (docs/09 §৩ rule 9):
    // modules name those routes "money.*" and "reactivation.*".
    'readonly_allowed_routes' => ['language', 'login', 'login.store', 'logout', 'step-up', 'impersonation.*', 'password.update', 'money.*', 'reactivation.*'],
];
