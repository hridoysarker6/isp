<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use Illuminate\Support\Facades\DB;

/** Wallet = the customer's CUSTOMER_WALLET balance in the ledger; there is no separate wallets table (docs/08). */
final class Wallets
{
    public function balance(int $customerId): int
    {
        return $this->partyBalance('CUSTOMER_WALLET', $customerId);
    }

    public function receivable(int $customerId): int
    {
        return $this->partyBalance('AR_CUSTOMER', $customerId);
    }

    private function partyBalance(string $code, int $customerId): int
    {
        return (int) DB::connection('tenant')->table('party_balances')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'party_balances.account_id')
            ->where('ledger_accounts.code', $code)->where('party_balances.party_type', 'customer')->where('party_balances.party_id', $customerId)
            ->value('party_balances.balance_minor');
    }
}
