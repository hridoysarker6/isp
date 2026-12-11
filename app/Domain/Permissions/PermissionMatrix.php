<?php

declare(strict_types=1);

namespace App\Domain\Permissions;

/**
 * Single source of the staff permission matrix (docs/13 §৪). Seeder, resolver and tests all read this.
 * Column order: OW MG AC SP OP CL TC NW AU. F = ● full, L = ◐ limited, V = ○ view only, - = none.
 */
final class PermissionMatrix
{
    public const ROLES = ['owner', 'manager', 'accountant', 'support', 'operator', 'collector', 'technician', 'network', 'auditor'];

    /** @var array<string, array{name: string, rank: int}> */
    public const ROLE_META = [
        'owner' => ['name' => 'Owner', 'rank' => 100],
        'manager' => ['name' => 'Manager', 'rank' => 80],
        'accountant' => ['name' => 'Accountant', 'rank' => 60],
        'support' => ['name' => 'Support', 'rank' => 40],
        'network' => ['name' => 'Network Engineer', 'rank' => 40],
        'operator' => ['name' => 'Entry Operator', 'rank' => 30],
        'collector' => ['name' => 'Collector', 'rank' => 20],
        'technician' => ['name' => 'Technician', 'rank' => 20],
        'auditor' => ['name' => 'Auditor', 'rank' => 10],
    ];

    /** Re-verification (step-up) needed (docs/13 §৭). */
    public const STEP_UP = [
        'customers.export', 'customers.secret.reveal', 'payments.refund', 'payments.reverse', 'gateways.configure',
        'sms.gateway.manage', 'routers.credentials.rotate', 'settings.security', 'settings.suspension', 'users.manage',
        'roles.manage', 'data.backup_export', 'audit.export', 'network.settings', 'compliance.ip_lookup', 'compliance.export',
    ];

    /** Need two distinct approvers (docs/13 §৬). */
    public const DUAL_APPROVAL = ['service.hold.abuse_legal'];

    /** permission => role limit key; amounts are checked against role_limits when the grade is limited. */
    public const LIMIT_KEYS = [
        'discounts.apply' => 'discount_percent',
        'service.promise' => 'promise_days',
        'payments.refund' => 'refund_minor',
        'latefee.waive' => 'latefee_waive_minor',
        'payments.backdate' => 'backdate_days',
        'sms.send_bulk' => 'bulk_sms_count',
        'expenses.approve' => 'expense_approve_minor',
    ];

    /** The limits some action really checks today; only these are offered for editing. */
    public const ENFORCED_LIMITS = [
        'payments.refund' => 'refund_minor',
        'service.promise' => 'promise_days',
        'discounts.apply' => 'discount_percent',
        'payments.backdate' => 'backdate_days',
    ];

    /** Default role limits (docs/13 §৫). Money in poisha. */
    public const DEFAULT_LIMITS = [
        'manager' => ['discount_percent' => 10, 'promise_days' => 7, 'refund_minor' => 100_000, 'bulk_sms_count' => 500, 'expense_approve_minor' => 1_000_000],
        'accountant' => ['discount_percent' => 5, 'promise_days' => 3, 'refund_minor' => 200_000, 'latefee_waive_minor' => 30_000, 'backdate_days' => 2, 'bulk_sms_count' => 100, 'expense_approve_minor' => 500_000],
        'support' => ['discount_percent' => 0, 'promise_days' => 3, 'refund_minor' => 0, 'latefee_waive_minor' => 10_000],
        'operator' => ['discount_percent' => 0, 'refund_minor' => 0],
        'collector' => ['discount_percent' => 0, 'refund_minor' => 0],
    ];

    /** @var array<string, string> */
    private const ROWS = [
        // ৪.১ customers
        'customers.view' => 'FFVFFLLVV', 'customers.create' => 'FF-LF-L--', 'customers.edit' => 'FF-FL----',
        'customers.kyc.view' => 'FF-LL---V', 'customers.kyc.approve' => 'FF-------', 'customers.transfer' => 'FL-------',
        'customers.archive' => 'FL-------', 'customers.export' => 'FLF-----L', 'customers.import' => 'FL-------',
        'customers.secret.reveal' => 'LL-L--LF-', 'customers.secret.reset' => 'FF-F--FF-',
        // ৪.২ connections and service control
        'connections.create' => 'FF-LF-LF-', 'connections.change_package' => 'FF-L---L-', 'connections.change_network' => 'FL----LF-',
        'service.hold.manual' => 'FF-L---L-', 'service.hold.abuse_legal' => 'FL-----L-', 'service.unblock' => 'FF-L---L-',
        'service.promise' => 'FFLL-L---', 'service.exempt' => 'FL-------', 'service.pause' => 'FF-L-----',
        'service.force_sync' => 'FF-L---F-', 'service.terminate' => 'FL-------', 'service.reinstate' => 'FL-------',
        'suspension.run.approve' => 'FL-------',
        // ৪.৩ billing and payments
        'invoices.view' => 'FFFLVL--V', 'invoices.adjust' => 'FLF------', 'invoices.void' => 'FLL------',
        'discounts.apply' => 'FLLL-L---', 'discounts.approve' => 'FL-------', 'latefee.waive' => 'FFLL-----',
        'writeoff.propose' => 'FLF------', 'writeoff.approve' => 'F--------', 'recharge.apply' => 'FFFFFL---',
        'payments.receive.cash' => 'FFFFFF---', 'teller.session.open' => 'FFFFF----', 'teller.session.close' => 'FFFFF----',
        'payments.receive.digital_manual' => 'FFFFLL---', 'payments.view' => 'FFFLLL--V', 'payments.reverse' => 'FLL------',
        'payments.refund' => 'FLL------', 'payments.backdate' => 'F-L------', 'unmatched.view' => 'FFFFL---V',
        'unmatched.match' => 'FFFFL----', 'unmatched.unmatch' => 'FLF------', 'claims.review' => 'FFFF-----',
        'reconcile.import_statement' => 'FLF------', 'settlements.submit' => 'FFFFFF---', 'settlements.approve' => 'FLF------',
        'unmatched.conflict.resolve' => 'FLF------', 'wallet.adjust' => 'F-L------',
        'payments.tax_deduction.record' => 'FLF-----V', 'payments.tax_deduction.verify' => 'F-F------',
        'gateways.configure' => 'F--------', 'sms_forwarder.manage' => 'FL-------',
        // ৪.৪ resellers
        'resellers.view' => 'FFFV----V', 'resellers.manage' => 'FL-------', 'resellers.wallet.topup_approve' => 'FLF------',
        'resellers.wallet.adjust' => 'F-L------', 'resellers.commission.pay' => 'F-F------',
        // ৪.৫ network
        'routers.view' => 'FF-V--VFV', 'routers.manage' => 'F------F-', 'routers.credentials.rotate' => 'F------F-',
        'olt.view' => 'FF-F--FFV', 'olt.manage' => 'F------F-', 'commands.view' => 'FF-L---FV', 'commands.retry' => 'FL-L---F-',
        'commands.cancel' => 'F------F-', 'network.settings' => 'F------L-', 'network.external_changes.view' => 'FL-----VF',
        'compliance.ip_lookup' => 'F------LV', 'compliance.export' => 'F-------V', 'network.diagram.edit' => 'FL----LF-',
        'migration.run' => 'F------L-',
        // hotspot vouchers
        'vouchers.view' => 'FFVFFF--V', 'vouchers.sell' => 'FF--FF---', 'vouchers.manage' => 'FF-------',
        // ৪.৬ support, tasks, inventory
        'tickets.view' => 'FFVFL-LLV', 'tickets.create' => 'FF-FFLLF-', 'tickets.assign' => 'FF-F---L-', 'tickets.close' => 'FF-F--LL-',
        'tasks.execute' => '-----LFL-', 'tasks.assign' => 'FF-L---L-', 'outage.declare' => 'FF-L---F-',
        'inventory.view' => 'FFV---LVV', 'inventory.move' => 'FF----L--', 'inventory.adjust' => 'FLL------', 'assets.assign' => 'FF--L-FL-',
        // ৪.৭ accounting, HR, reports
        'expenses.create' => 'FLF------', 'expenses.approve' => 'FLL------', 'reports.financial' => 'FLF-----V',
        'reports.operational' => 'FFLL---LV', 'accounting.period_lock' => 'F-L------', 'hr.employees.manage' => 'FLL------',
        'hr.salary.view' => 'F-L-----V', 'hr.salary.process' => 'F-L------', 'targets.set' => 'FF-------',
        // ৪.৮ messaging
        'sms.send_single' => 'FFLFFL---', 'sms.send_bulk' => 'FFL----L-', 'sms.templates.edit' => 'FL-------',
        'sms.gateway.manage' => 'F--------', 'sms.credit.topup' => 'F--------', 'sms.logs.view' => 'FFLL----V',
        // ৪.৯ settings and administration
        'settings.billing' => 'FVL-----V', 'settings.suspension' => 'FL------V', 'settings.payments' => 'F-L-----V',
        'settings.reseller' => 'FL------V', 'settings.ui_branding' => 'FL-------', 'settings.security' => 'F-------V',
        'devices.manage' => 'FL-------', 'collectors.manage' => 'FL-------', 'collector.use' => '-----F---',
        'users.manage' => 'FL-------', 'roles.manage' => 'F--------', 'audit.view' => 'FL------F', 'audit.export' => 'F-------L',
        'data.backup_export' => 'F--------', 'saas.billing.view' => 'FVV------',
        // ৪.১০ ISP structure and catalogue
        'org.manage' => 'FL-------', 'packages.view' => 'FFVVVVVVV', 'packages.manage' => 'FL-------',
    ];

    /** @return list<string> */
    public static function permissions(): array
    {
        return array_keys(self::ROWS);
    }

    public static function exists(string $permission): bool
    {
        return isset(self::ROWS[$permission]);
    }

    /** @return array<string, Grade> role code => grade for one permission */
    public static function grades(string $permission): array
    {
        $row = self::ROWS[$permission] ?? throw new PermissionException("Unknown permission {$permission}.");
        $out = [];
        foreach (self::ROLES as $i => $role) {
            $grade = Grade::fromMark($row[$i]);
            if ($grade !== null) {
                $out[$role] = $grade;
            }
        }

        return $out;
    }

    public static function requiresStepUp(string $permission): bool
    {
        return in_array($permission, self::STEP_UP, true);
    }

    public static function isDual(string $permission): bool
    {
        return in_array($permission, self::DUAL_APPROVAL, true);
    }

    public static function limitKey(string $permission): ?string
    {
        return self::LIMIT_KEYS[$permission] ?? null;
    }

    /** View-only grades are enough for permissions that are reads by name or when the caller says it only reads. */
    public static function isRead(string $permission): bool
    {
        return str_ends_with($permission, '.view');
    }

    public static function module(string $permission): string
    {
        return explode('.', $permission)[0];
    }
}
