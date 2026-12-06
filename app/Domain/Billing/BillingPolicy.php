<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use App\Domain\Settings\ScopeContext;
use App\Domain\Settings\SettingsResolver;
use Carbon\CarbonImmutable;

/** The billing rules in force on one day, read once so one invoice never mixes two rule sets (docs/10 §১৩). */
final readonly class BillingPolicy
{
    public function __construct(
        public string $rounding,
        public bool $vatRegistered,
        public int $vatRateBp,
        public string $vatMode,
        public bool $prorationEnabled,
        public string $prorationMethod,
        public string $daysBasis,
        public int $dueOffset,
        public int $generateDaysBefore,
        public int $minInvoiceMinor,
        public bool $autoApplyWallet,
        public string $postpaidInvoiceAt,
        public string $revenueRecognition,
        public int $graceDays,
    ) {}

    public static function resolve(SettingsResolver $s, CarbonImmutable $on, ?ScopeContext $scope = null): self
    {
        return new self(
            rounding: (string) $s->get('billing.rounding', $scope, $on),
            vatRegistered: $s->get('tax.registration_type', $scope, $on) === 'vat_registered',
            vatRateBp: (int) $s->get('tax.vat.rate_bp', $scope, $on),
            vatMode: (string) $s->get('tax.vat.mode', $scope, $on),
            prorationEnabled: (bool) $s->get('billing.proration.enabled', $scope, $on),
            prorationMethod: (string) $s->get('billing.proration.method', $scope, $on),
            daysBasis: (string) $s->get('billing.proration.days_basis', $scope, $on),
            dueOffset: (int) $s->get('billing.due_day_offset', $scope, $on),
            generateDaysBefore: (int) $s->get('billing.invoice_generate_days_before', $scope, $on),
            minInvoiceMinor: (int) $s->get('billing.min_invoice_minor', $scope, $on),
            autoApplyWallet: (bool) $s->get('billing.auto_apply_wallet', $scope, $on),
            postpaidInvoiceAt: (string) $s->get('billing.postpaid.invoice_at', $scope, $on),
            revenueRecognition: (string) $s->get('accounting.revenue_recognition', $scope, $on),
            graceDays: (int) $s->get('suspend.grace_days', $scope, $on),
        );
    }

    /** @return array<string, mixed> stored with the invoice so an old invoice can still be explained */
    public function snapshot(): array
    {
        return [
            'rounding' => $this->rounding, 'vat_registered' => $this->vatRegistered, 'vat_rate_bp' => $this->vatRateBp, 'vat_mode' => $this->vatMode,
            'proration' => $this->prorationEnabled ? $this->prorationMethod : 'off', 'days_basis' => $this->daysBasis,
            'due_offset' => $this->dueOffset, 'revenue_recognition' => $this->revenueRecognition,
        ];
    }
}
