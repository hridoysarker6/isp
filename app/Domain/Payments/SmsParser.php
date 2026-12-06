<?php

declare(strict_types=1);

namespace App\Domain\Payments;

/**
 * Reads a bKash/Nagad confirmation SMS (docs/11 §৭.২). Unknown wording returns null; the caller keeps it as "unparsed"
 * so an operator can add a rule instead of the money silently vanishing.
 */
final class SmsParser
{
    public const VERSION = 'p1';

    /** Sender IDs we accept; the server checks this again even though the phone app filters (docs/11 §৭.১). */
    public const SENDERS = ['bkash' => 'bkash', 'nagad' => 'nagad', 'rocket' => '16216'];

    public static function providerFor(string $sender): ?string
    {
        $s = mb_strtolower(trim($sender));
        foreach (self::SENDERS as $provider => $id) {
            if ($s === $id) {
                return $provider;
            }
        }

        return null;
    }

    /** @return array{provider: string, type: string, trx_id: string, amount_minor: int, sender: ?string, balance_minor: ?int, reference: ?string}|null */
    public static function parse(string $provider, string $body): ?array
    {
        $text = trim(preg_replace('/\s+/u', ' ', $body) ?? '');
        $credit = $provider === 'bkash'
            ? preg_match('/received Tk\s*([\d,]+(?:\.\d{1,2})?)\s*from\s*(\d{11})/i', $text, $m) === 1
            : preg_match('/(?:Money Received|received).{0,40}?(?:Amount:?\s*)?Tk\s*([\d,]+(?:\.\d{1,2})?).{0,40}?(?:Sender:?|from)\s*(\d{11})/i', $text, $m) === 1;
        $debit = ! $credit && preg_match('/(?:sent|Cash Out|Payment|Send Money|Cashout)\b.{0,30}?Tk\s*([\d,]+(?:\.\d{1,2})?)/i', $text, $d) === 1;
        if (! $credit && ! $debit) {
            return null;
        }
        $trx = preg_match('/(?:TrxID|TxnID|Txn ID|TrxId)\s*:?\s*([A-Z0-9]{6,20})/i', $text, $t) === 1 ? strtoupper($t[1]) : null;
        if ($trx === null) {
            return null;
        }
        $balance = preg_match('/Balance:?\s*Tk\s*([\d,]+(?:\.\d{1,2})?)/i', $text, $b) === 1 ? self::minor($b[1]) : null;
        $reference = preg_match('/Ref(?:erence)?:?\s*([A-Za-z0-9._-]{3,30})/i', $text, $r) === 1 && strcasecmp($r[1], 'N/A') !== 0 ? $r[1] : null;

        return [
            'provider' => $provider, 'type' => $credit ? 'credit' : 'debit', 'trx_id' => $trx,
            'amount_minor' => self::minor($credit ? $m[1] : $d[1]), 'sender' => $credit ? $m[2] : null, 'balance_minor' => $balance, 'reference' => $reference,
        ];
    }

    /** "1,234.5" -> 123450 poisha, without ever touching a float. */
    public static function minor(string $taka): int
    {
        $clean = str_replace(',', '', $taka);
        [$whole, $frac] = array_pad(explode('.', $clean, 2), 2, '0');

        return ((int) $whole) * 100 + (int) str_pad(substr($frac, 0, 2), 2, '0');
    }
}
