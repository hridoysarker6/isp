<?php

declare(strict_types=1);

namespace App\Domain\Sms;

use App\Domain\Billing\BusinessClock;
use App\Domain\Settings\SettingsResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Due and expiry reminders on a schedule such as "-3,-1,0" days from the due/expiry date (docs/10 §২০.৭). Once per day offset. */
final class Reminders
{
    public function __construct(
        private readonly SettingsResolver $settings,
        private readonly Messaging $messaging,
        private readonly BusinessClock $clock,
    ) {}

    /** @return array{due: int, expiry: int} messages queued */
    public function run(?CarbonImmutable $today = null): array
    {
        $today ??= $this->clock->today();
        $offsets = array_values(array_filter(array_map('trim', explode(',', (string) $this->settings->get('sms.reminder.schedule'))), fn (string $s): bool => preg_match('/^-?\d{1,2}$/', $s) === 1));
        $db = DB::connection('tenant');
        $due = 0;
        $expiry = 0;
        foreach ($offsets as $offset) {
            $n = (int) $offset;
            $day = $today->subDays($n)->toDateString(); // offset -3 => things due in 3 days
            foreach ($db->table('invoices')->whereIn('status', ['issued', 'partial'])->where('due_date', $day)->get() as $inv) {
                $owed = (int) $inv->total_minor - (int) $inv->paid_minor - (int) $inv->credited_minor - (int) $inv->written_off_minor;
                if ($owed > 0 && $this->messaging->queue((int) $inv->customer_id, 'due_reminder', ['amount' => $this->taka($owed), 'due' => (string) $inv->due_date], "remind:inv:{$inv->id}:{$n}") !== null) {
                    $due++;
                }
            }
            foreach ($db->table('connections')->where('billing_type', 'recharge')->where('status', 'active')->where('expires_on', $day)->get() as $c) {
                if ($this->messaging->queue((int) $c->customer_id, 'expiry_reminder', ['expires' => (string) $c->expires_on], "remind:conn:{$c->id}:{$c->expires_on}:{$n}") !== null) {
                    $expiry++;
                }
            }
        }

        return ['due' => $due, 'expiry' => $expiry];
    }

    private function taka(int $minor): string
    {
        $whole = intdiv($minor, 100);
        $frac = $minor % 100;

        return $frac === 0 ? (string) $whole : $whole.'.'.str_pad((string) $frac, 2, '0', STR_PAD_LEFT);
    }
}
