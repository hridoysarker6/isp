<?php

declare(strict_types=1);

namespace App\Domain\Service;

use App\Domain\Billing\BusinessClock;
use App\Domain\Settings\SettingsResolver;
use App\Domain\Sms\Messaging;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Keeps a connection's billing holds honest: lifts them when the money arrives, defers them on part payment,
 * and moves them up the ladder as days pass (docs/10 §৯, docs/12 §৩ and §৭). Safe to call as often as you like.
 */
final class Reactivation
{
    public function __construct(
        private readonly ConnectionStateService $state,
        private readonly DueAssessor $assessor,
        private readonly SettingsResolver $settings,
        private readonly BusinessClock $clock,
        private readonly Messaging $sms,
    ) {}

    /** After a payment, recharge or invoice change: look at every connection of the customer. */
    public function forCustomer(int $customerId, string $trigger): int
    {
        $n = 0;
        foreach (DB::connection('tenant')->table('connections')->where('customer_id', $customerId)->pluck('id') as $id) {
            $n += $this->maintain((int) $id, $trigger) ? 1 : 0;
        }

        return $n;
    }

    /** @return bool true when something about the line's holds changed */
    public function maintain(int $connectionId, string $trigger): bool
    {
        return DB::connection('tenant')->transaction(function () use ($connectionId, $trigger): bool {
            $db = DB::connection('tenant');
            $conn = $db->table('connections')->where('id', $connectionId)->first();
            if ($conn === null) {
                return false;
            }
            $holds = $db->table('connection_holds')->where('connection_id', $connectionId)->whereNull('cleared_at')->whereIn('reason_code', ServiceStateResolver::BILLING_REASONS)->get();
            $cleared = false;
            // holds that ran out on their own (a manual block with an end date, a finished pause) are tidied here too
            $changed = $this->clearExpired($connectionId, $trigger);
            if ($holds->isEmpty()) {
                $this->state->reevaluate($connectionId, $trigger);

                return $changed;
            }
            $a = $this->assessor->assess($conn);
            $today = $this->clock->today();
            foreach ($holds as $hold) {
                if ($hold->reason_code !== $a['reason'] || $a['since'] === null) {
                    $this->state->clearHold($connectionId, (string) $hold->reason_code, null, $trigger);
                    $changed = $cleared = true;

                    continue;
                }
                $changed = $this->stillOwing($conn, $hold, $a['overdue_minor'], $today, $trigger) || $changed;
            }
            if ($cleared) {
                $this->afterRelease($conn);
            }

            return $changed;
        });
    }

    private function stillOwing(stdClass $conn, stdClass $hold, int $overdue, CarbonImmutable $today, string $trigger): bool
    {
        $now = $this->clock->nowUtc();
        $meta = $hold->meta === null ? [] : (array) json_decode((string) $hold->meta, true);
        $initial = (int) ($meta['overdue_at_set'] ?? $overdue);

        if ($hold->deferred_until !== null && $hold->deferred_until > $now) {
            return false; // a promise or a part payment is holding it off
        }
        if ($hold->deferred_until !== null) {
            // the deferral ran out and money is still owed: the ladder starts again from the first step
            $level = ServiceStateResolver::ladderLevel($this->action($conn), 0, $this->escalateAfter($conn));
            DB::connection('tenant')->table('connection_holds')->where('id', $hold->id)->update([
                'deferred_until' => null, 'stage_since' => $now, 'level' => $level, 'meta' => json_encode(['overdue_at_set' => $overdue] + $meta, JSON_THROW_ON_ERROR),
            ]);
            $this->state->reevaluate((int) $conn->id, $trigger);

            return true;
        }

        $policy = $this->settings->get('reactivate.required_paid', $this->assessor->scope($conn));
        $paid = max(0, $initial - $overdue);
        $pct = $this->settings->int('reactivate.min_percent', $this->assessor->scope($conn));
        $partial = $hold->reason_code === 'billing_overdue' && $initial > 0
            && (($policy === 'any' && $paid > 0) || ($policy === 'min_percent' && $paid * 100 >= $initial * $pct));
        if ($partial && $this->settings->bool('reactivate.auto', $this->assessor->scope($conn))) {
            $until = $today->addDays($this->settings->int('reactivate.partial_defer_days', $this->assessor->scope($conn)));
            $this->state->updateHold((int) $conn->id, (string) $hold->reason_code, null, $this->endOfDay($until), true, $trigger);
            $this->sms->queue((int) $conn->customer_id, 'partial_restore', ['until' => $until->toDateString()], "defer:{$conn->id}:{$until->toDateString()}", urgent: true);

            return true;
        }

        $days = $this->clock->dateOf((string) ($hold->stage_since ?? $hold->set_at))->diffInDays($today);
        $level = ServiceStateResolver::ladderLevel($this->action($conn), (int) $days, $this->escalateAfter($conn));
        if (ServiceStateResolver::harsher($level, (string) $hold->level)) {
            $this->state->updateHold((int) $conn->id, (string) $hold->reason_code, $level, null, false, $trigger);

            return true;
        }

        return false;
    }

    private function clearExpired(int $connectionId, string $trigger): bool
    {
        $db = DB::connection('tenant');
        $any = false;
        foreach ($db->table('connection_holds')->where('connection_id', $connectionId)->whereNull('cleared_at')->whereNotNull('expires_at')->where('reason_code', '!=', 'customer_pause')->where('expires_at', '<=', $this->clock->nowUtc())->get() as $h) {
            $this->state->clearHold($connectionId, (string) $h->reason_code, null, $trigger);
            $any = true;
        }

        return $any;
    }

    /** Payment accepted but the line stays shut for another reason: say so, instead of leaving the customer guessing (docs/12 §৭). */
    private function afterRelease(stdClass $conn): void
    {
        $level = (string) DB::connection('tenant')->table('connections')->where('id', $conn->id)->value('service_level');
        if ($level !== ServiceStateResolver::FULL) {
            $version = (int) DB::connection('tenant')->table('connections')->where('id', $conn->id)->value('state_version');
            $this->sms->queue((int) $conn->customer_id, 'blocked_other_reason', [], "blocked:{$conn->id}:{$version}", urgent: true);
        }
    }

    private function action(stdClass $conn): string
    {
        return (string) $this->settings->get('suspend.action', $this->assessor->scope($conn));
    }

    private function escalateAfter(stdClass $conn): int
    {
        return $this->settings->int('suspend.escalate_after_days', $this->assessor->scope($conn));
    }

    /** The last moment of a Dhaka calendar day, in UTC: a promise "until the 20th" holds through the 20th. */
    public function endOfDay(CarbonImmutable $date): string
    {
        return CarbonImmutable::parse($date->format('Y-m-d').' 00:00:00', BusinessClock::TIMEZONE)->addDay()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
