<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use Illuminate\Support\Facades\DB;

/** Nightly invariants that tie invoices, payments and the ledger together (docs/10 §১২). Returns what is wrong; never fixes. */
final class BillingVerifier
{
    /** @return list<string> human-readable problems, empty when every figure agrees */
    public function problems(): array
    {
        $db = DB::connection('tenant');
        $out = [];

        // (খ) an invoice's paid amount equals its payment allocations plus live wallet applications
        $rows = $db->table('invoices')->where('status', '!=', 'void')->get(['id', 'invoice_no', 'paid_minor']);
        foreach ($rows as $inv) {
            $paid = (int) $db->table('payment_allocations')->where('invoice_id', $inv->id)->whereNull('reversed_at')->sum('amount_minor')
                + (int) $db->table('wallet_applications')->where('invoice_id', $inv->id)->whereNull('reversed_at')->sum('amount_minor');
            if ($paid !== (int) $inv->paid_minor) {
                $out[] = "Invoice {$inv->invoice_no}: paid {$inv->paid_minor} but allocations add up to {$paid}.";
            }
        }

        // (চ) each customer's receivable equals what their open invoices still say they owe
        $ar = $db->table('party_balances')->join('ledger_accounts', 'ledger_accounts.id', '=', 'party_balances.account_id')
            ->where('ledger_accounts.code', 'AR_CUSTOMER')->pluck('party_balances.balance_minor', 'party_balances.party_id');
        $owed = $db->table('invoices')->whereIn('status', ['issued', 'partial'])->groupBy('customer_id')
            ->selectRaw('customer_id, SUM(total_minor - paid_minor - credited_minor - written_off_minor) as o')->pluck('o', 'customer_id');
        foreach ($ar->keys()->merge($owed->keys())->unique() as $customerId) {
            if ((int) ($ar[$customerId] ?? 0) !== (int) ($owed[$customerId] ?? 0)) {
                $out[] = "Customer {$customerId}: receivable ".(int) ($ar[$customerId] ?? 0).' but open invoices say '.(int) ($owed[$customerId] ?? 0).'.';
            }
        }

        // (ঘ) a customer wallet is never negative
        $neg = $db->table('party_balances')->join('ledger_accounts', 'ledger_accounts.id', '=', 'party_balances.account_id')
            ->where('ledger_accounts.code', 'CUSTOMER_WALLET')->where('party_balances.balance_minor', '<', 0)->pluck('party_balances.party_id');
        foreach ($neg as $customerId) {
            $out[] = "Customer {$customerId}: wallet is negative.";
        }

        // (ছ) UNEARNED_REVENUE equals the schedule still waiting to be earned
        $unearned = -1 * (int) $db->table('journal_lines')->join('ledger_accounts', 'ledger_accounts.id', '=', 'journal_lines.account_id')
            ->where('ledger_accounts.code', 'UNEARNED_REVENUE')->selectRaw('COALESCE(SUM(debit_minor) - SUM(credit_minor), 0) as n')->value('n');
        $waiting = (int) $db->table('revenue_schedule')->whereNull('recognized_at')->whereNull('cancelled_at')->selectRaw('COALESCE(SUM(amount_minor - discount_minor), 0) as n')->value('n');
        if ($unearned !== $waiting) {
            $out[] = "Unearned revenue is {$unearned} but the schedule holds {$waiting}.";
        }

        return $out;
    }
}
