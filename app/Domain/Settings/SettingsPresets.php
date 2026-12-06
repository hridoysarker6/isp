<?php

declare(strict_types=1);

namespace App\Domain\Settings;

use InvalidArgumentException;

/** Onboarding presets (docs/09 §1): tenant-scope values applied on top of the defaults. */
final class SettingsPresets
{
    /** @var array<string, array<string, mixed>> */
    private const PRESETS = [
        'home_isp' => ['billing.type' => 'prepaid_invoice', 'billing.cycle' => 'calendar_month', 'billing.mode' => 'per_connection'],
        'postpaid_cycle' => ['billing.type' => 'postpaid', 'billing.cycle' => 'anniversary', 'billing.postpaid.invoice_at' => 'cycle_end'],
        'reseller_based' => ['billing.type' => 'prepaid_invoice', 'billing.cycle' => 'calendar_month', 'billing.mode' => 'consolidated'],
        'corporate' => ['billing.type' => 'postpaid', 'billing.cycle' => 'calendar_month', 'billing.mode' => 'consolidated', 'billing.postpaid.invoice_at' => 'cycle_start'],
    ];

    public function __construct(private readonly SettingsService $service) {}

    /** @return list<string> */
    public function names(): array
    {
        return array_keys(self::PRESETS);
    }

    public function apply(string $preset, ?int $changedBy = null): void
    {
        $values = self::PRESETS[$preset] ?? throw new InvalidArgumentException("Unknown preset '{$preset}'.");
        foreach ($values as $key => $value) {
            $this->service->set($key, ScopeType::Tenant, ScopeType::TENANT_ID, $value, null, $changedBy, allowBackdate: true);
        }
    }
}
