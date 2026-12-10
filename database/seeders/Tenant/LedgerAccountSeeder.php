<?php

declare(strict_types=1);

namespace Database\Seeders\Tenant;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** System chart of accounts (docs/08 §২.৫). Re-runnable. */
final class LedgerAccountSeeder extends Seeder
{
    /** @var array<string, array{0: string, 1: string, 2: ?string}> code => [name, type, party_type] */
    private const ACCOUNTS = [
        'AR_CUSTOMER' => ['Accounts receivable', 'asset', 'customer'],
        'CASH_ON_HAND' => ['Cash on hand', 'asset', 'money_account'],
        'BKASH_CLEARING' => ['bKash clearing', 'asset', 'money_account'],
        'NAGAD_CLEARING' => ['Nagad clearing', 'asset', 'money_account'],
        'BANK' => ['Bank', 'asset', 'money_account'],
        'AIT_RECEIVABLE' => ['AIT receivable', 'asset', null],
        'VDS_RECEIVABLE' => ['VDS receivable', 'asset', null],
        'REVENUE_SUBSCRIPTION' => ['Subscription revenue', 'income', null],
        'REVENUE_CONNECTION_FEE' => ['Connection fee revenue', 'income', null],
        'LATE_FEE_REVENUE' => ['Late fee revenue', 'income', null],
        'BAD_DEBT_RECOVERED' => ['Bad debt recovered', 'income', null],
        'UNEARNED_REVENUE' => ['Unearned revenue', 'liability', null],
        'VAT_PAYABLE' => ['VAT payable', 'liability', null],
        'CUSTOMER_WALLET' => ['Customer wallet', 'liability', 'customer'],
        'RESELLER_WALLET' => ['Reseller wallet', 'liability', 'reseller'],
        'RESELLER_WHOLESALE_CLEARING' => ['Reseller wholesale clearing', 'liability', null],
        'RESELLER_MARGIN_PAYABLE' => ['Reseller margin payable', 'liability', null],
        'DISCOUNT_GIVEN' => ['Discount given', 'expense', null],
        'COMMISSION_EXPENSE' => ['Commission expense', 'expense', null],
        'RESELLER_COMMISSION_EXPENSE' => ['Reseller commission expense', 'expense', null],
        'WRITE_OFF_EXPENSE' => ['Write-off expense', 'expense', null],
        'GATEWAY_FEE_EXPENSE' => ['Gateway fee expense', 'expense', null],
        'OPENING_BALANCE_EQUITY' => ['Opening balance equity', 'equity', null],
        'OPERATING_EXPENSE' => ['Operating expense', 'expense', null],
        'SALARY_EXPENSE' => ['Salary expense', 'expense', null],
        'EMPLOYEE_ADVANCE' => ['Employee advances', 'asset', null],
        'FIXED_ASSETS' => ['Network equipment & fixed assets', 'asset', null],
    ];

    public function run(): void
    {
        foreach (self::ACCOUNTS as $code => [$name, $type, $party]) {
            DB::connection('tenant')->table('ledger_accounts')->updateOrInsert(
                ['code' => $code],
                ['name' => $name, 'type' => $type, 'party_type' => $party, 'is_system' => true],
            );
        }
    }
}
