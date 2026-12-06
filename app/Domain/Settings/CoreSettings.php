<?php

declare(strict_types=1);

namespace App\Domain\Settings;

use App\Domain\Settings\ScopeType as S;

/** Settings known today (docs/09 §২). Each module adds its own as it is built. */
final class CoreSettings
{
    /** @return list<SettingDefinition> */
    public static function definitions(): array
    {
        $tpr = [S::Tenant, S::Package, S::Reseller];

        return [
            new SettingDefinition('billing.mode', 'enum', 'per_connection', [S::Tenant, S::Reseller], ['per_connection', 'consolidated']),
            new SettingDefinition('billing.type', 'enum', 'prepaid_invoice', $tpr, ['prepaid_invoice', 'postpaid', 'recharge']),
            new SettingDefinition('billing.cycle', 'enum', 'calendar_month', $tpr, ['calendar_month', 'anniversary', 'custom_day']),
            new SettingDefinition('billing.cycle_day', 'int', 1, [S::Tenant], min: 1, max: 28),
            new SettingDefinition('billing.invoice_generate_days_before', 'int', 5, [S::Tenant], min: 0, max: 28),
            new SettingDefinition('billing.due_day_offset', 'int', 10, [S::Tenant, S::Package, S::Reseller, S::Customer], min: 0, max: 90),
            new SettingDefinition('billing.proration.enabled', 'bool', true, $tpr),
            new SettingDefinition('billing.proration.method', 'enum', 'daily', $tpr, ['daily', 'half_month', 'full_month', 'free_until_next_cycle']),
            new SettingDefinition('billing.proration.days_basis', 'enum', 'actual_days', [S::Tenant], ['actual_days', '30']),
            new SettingDefinition('billing.connection_fee.default_minor', 'minor', 0, [S::Tenant, S::Branch, S::Zone, S::Package]),
            new SettingDefinition('billing.late_fee.enabled', 'bool', false, $tpr),
            new SettingDefinition('billing.late_fee.type', 'enum', 'fixed', $tpr, ['fixed', 'percent']),
            new SettingDefinition('billing.late_fee.value', 'int', 0, $tpr, min: 0),
            new SettingDefinition('billing.late_fee.after_days', 'int', 10, [S::Tenant], min: 0, max: 90),
            new SettingDefinition('billing.discount.max_percent_without_approval', 'int', 0, [S::Tenant], min: 0, max: 100),
            new SettingDefinition('billing.discount.stackable', 'bool', false, [S::Tenant]),
            new SettingDefinition('billing.rounding', 'enum', 'nearest_1', [S::Tenant], ['none', 'nearest_1', 'nearest_5', 'up']),
            new SettingDefinition('billing.min_invoice_minor', 'minor', 0, [S::Tenant]),
            new SettingDefinition('billing.auto_apply_wallet', 'bool', true, [S::Tenant, S::Customer]),
            new SettingDefinition('billing.invoice_no_format', 'string', 'INV-{YYYY}{MM}-{SEQ:6}', [S::Tenant], min: 3, max: 60),
            new SettingDefinition('billing.receipt_no_format', 'string', 'RCT-{YYYY}{MM}-{SEQ:6}', [S::Tenant], min: 3, max: 60),
            new SettingDefinition('billing.postpaid.invoice_at', 'enum', 'cycle_end', [S::Tenant, S::Reseller, S::Customer], ['cycle_end', 'cycle_start']),
            new SettingDefinition('billing.vat_rounding', 'enum', 'per_invoice', [S::Tenant], ['per_invoice', 'per_line']),
            new SettingDefinition('billing.suspended.continue_billing', 'enum', 'while_restricted', [S::Tenant], ['always', 'while_restricted', 'never']),
            new SettingDefinition('validity.period_months', 'int', 1, [S::Tenant, S::Package, S::Reseller, S::Connection], min: 1, max: 24),
            new SettingDefinition('validity.extend_from', 'enum', 'current_expiry_if_active', [S::Tenant, S::Reseller], ['current_expiry_if_active', 'payment_date', 'current_expiry']),
            new SettingDefinition('validity.grace_counts_as_active', 'bool', true, [S::Tenant, S::Reseller]),
            new SettingDefinition('validity.charge_served_lapse_days', 'bool', true, [S::Tenant, S::Reseller]),
            new SettingDefinition('suspend.grace_days', 'int', 2, [S::Tenant, S::Package, S::Reseller, S::Customer, S::Connection], min: 0, max: 60),
            new SettingDefinition('suspend.action', 'enum', 'both', [S::Tenant, S::Reseller, S::Connection], ['disable_secret', 'restricted_profile', 'both']),
            new SettingDefinition('ui.numerals', 'enum', 'en', [S::Tenant, S::User], ['bn', 'en']),
            new SettingDefinition('branding.accent', 'enum', 'teal', [S::Tenant, S::Reseller], ['indigo', 'blue', 'teal', 'green', 'purple', 'magenta', 'orange', 'slate']),
            new SettingDefinition('api.rate_limit_per_min', 'int', 120, [S::Tenant], min: 10, max: 6000),
            new SettingDefinition('branding.display_name', 'string', '', [S::Tenant], min: 0, max: 80),
            new SettingDefinition('branding.logo_url', 'string', '', [S::Tenant, S::Reseller], min: 0, max: 300),
            new SettingDefinition('events.retention_days', 'int', 30, [S::Tenant], min: 1, max: 3650),
            new SettingDefinition('security.step_up.window_min', 'int', 5, [S::Tenant], min: 1, max: 60),
            new SettingDefinition('security.login.max_attempts', 'int', 5, [S::Tenant], min: 3, max: 20),
            new SettingDefinition('security.login.lock_minutes', 'int', 15, [S::Tenant], min: 1, max: 1440),
            new SettingDefinition('security.approval.expiry_hours', 'int', 24, [S::Tenant], min: 1, max: 720),
            new SettingDefinition('security.approval.sole_owner_self_approve', 'bool', true, [S::Tenant]),
        ];
    }
}
