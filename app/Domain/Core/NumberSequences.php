<?php

declare(strict_types=1);

namespace App\Domain\Core;

use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

/** Visible running numbers (customer id, invoice, receipt). The row is locked while a number is taken, so two clerks never get the same one. */
final class NumberSequences
{
    private const DEFAULTS = [
        'customer' => ['prefix' => 'C', 'pad' => 6, 'reset' => 'never'],
        'invoice' => ['prefix' => 'INV-', 'pad' => 6, 'reset' => 'yearly'],
        'receipt' => ['prefix' => 'RCT-', 'pad' => 6, 'reset' => 'yearly'],
        'ticket' => ['prefix' => 'TKT-', 'pad' => 5, 'reset' => 'never'],
        'reseller' => ['prefix' => 'RSL-', 'pad' => 4, 'reset' => 'never'],
    ];

    public function __construct(private readonly ClockInterface $clock) {}

    public function next(string $name): string
    {
        $defaults = self::DEFAULTS[$name] ?? throw new \InvalidArgumentException("Unknown number sequence {$name}.");
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $stamp = $now->format('Y-m-d H:i:s');

        return DB::connection('tenant')->transaction(function () use ($name, $defaults, $now, $stamp): string {
            DB::connection('tenant')->table('number_sequences')->insertOrIgnore([
                'name' => $name, 'prefix' => $defaults['prefix'], 'pad' => $defaults['pad'], 'reset_policy' => $defaults['reset'],
                'next_value' => 1, 'created_at' => $stamp, 'updated_at' => $stamp,
            ]);
            $row = DB::connection('tenant')->table('number_sequences')->where('name', $name)->lockForUpdate()->first() ?? throw new \RuntimeException('Sequence row missing.');
            $period = match ($row->reset_policy) {
                'yearly' => $now->format('Y'),
                'monthly' => $now->format('Ym'),
                default => null,
            };
            $value = (int) $row->next_value;
            if ($period !== null && $row->period_key !== $period) {
                $value = 1; // a new year/month starts again
            }
            DB::connection('tenant')->table('number_sequences')->where('name', $name)
                ->update(['next_value' => $value + 1, 'period_key' => $period, 'updated_at' => $stamp]);

            return $row->prefix.($period !== null ? $period.'-' : '').str_pad((string) $value, (int) $row->pad, '0', STR_PAD_LEFT);
        });
    }
}
