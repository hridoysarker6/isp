<?php

declare(strict_types=1);

namespace App\Domain\Service;

use App\Domain\Billing\BusinessClock;
use App\Domain\Settings\SettingsResolver;
use Illuminate\Support\Facades\DB;

/**
 * "Money may have arrived and we do not know" gate (docs/12 §৬.৩). When a place payments come in through is
 * silent or its balance chain is broken, customers who usually pay through it are not cut.
 */
final class IngestionHealth
{
    public function __construct(
        private readonly SettingsResolver $settings,
        private readonly BusinessClock $clock,
    ) {}

    /**
     * @return array{accounts: array<int, string>, escalated: array<int, string>}
     *                                                                            accounts: money account id => why it is unhealthy and still gating cuts;
     *                                                                            escalated: accounts that have been unhealthy past the maximum pause, where the owner must decide.
     */
    public function check(): array
    {
        if (! $this->settings->bool('suspend.pause_when_ingestion_unhealthy')) {
            return ['accounts' => [], 'escalated' => []];
        }
        $db = DB::connection('tenant');
        $offlineHours = $this->settings->int('suspend.ingestion_gate.offline_hours');
        $maxPause = $this->settings->int('suspend.ingestion_gate.max_pause_hours');
        $now = $this->clock->now();
        $unhealthy = []; // account id => [since, why]

        foreach ($db->table('sms_forwarder_devices')->where('is_active', true)->whereNotNull('money_account_id')->get() as $d) {
            $lastSeen = $d->last_seen_at ?? $d->created_at;
            $since = $this->clock->dateTimeOf((string) $lastSeen)->addHours($offlineHours);
            if ($since <= $now) {
                $unhealthy[(int) $d->money_account_id] = [$since, "forwarder {$d->name} offline"];
            }
        }
        foreach ($db->table('incoming_payments')->where('chain_status', 'broken')->whereNotNull('money_account_id')->where('created_at', '>=', $this->clock->nowUtcPlus('-48 hours'))->get(['money_account_id', 'created_at']) as $r) {
            $unhealthy[(int) $r->money_account_id] ??= [$this->clock->dateTimeOf((string) $r->created_at), 'balance chain broken'];
        }

        $accounts = [];
        $escalated = [];
        foreach ($unhealthy as $id => [$since, $why]) {
            if ($since->addHours($maxPause) <= $now) {
                $escalated[$id] = $why; // paused long enough: it no longer holds back cuts, the owner is told
            } else {
                $accounts[$id] = $why;
            }
        }

        return ['accounts' => $accounts, 'escalated' => $escalated];
    }

    /**
     * Customers who normally pay through the listed accounts (a payment there in the last 90 days).
     *
     * @param  list<int>  $accountIds
     * @return array<int, true> customer id => true
     */
    public function exposedCustomers(array $accountIds): array
    {
        if ($accountIds === []) {
            return [];
        }
        $ids = DB::connection('tenant')->table('payments')->whereIn('money_account_id', $accountIds)->where('status', 'completed')
            ->where('received_at', '>=', $this->clock->nowUtcPlus('-90 days'))->distinct()->pluck('customer_id');

        return array_fill_keys($ids->map(fn ($v): int => (int) $v)->all(), true);
    }
}
