<?php

declare(strict_types=1);

namespace App\Domain\Network;

use App\Domain\Encryption\TenantCipher;
use App\Domain\Events\Dto\EventData;
use App\Domain\Events\EventPublisher;
use App\Domain\Network\Snmp\SnmpClient;
use App\Domain\Network\Snmp\SnmpException;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

/**
 * Reads every ONU of an OLT over SNMP (read-only) and keeps the latest picture: online or not, receive power, and a flag for a
 * weak signal. A change (went offline, came back, signal turned weak) is published once as an event. An OLT that does not
 * answer changes nothing about its ONUs: we never guess that they went offline just because the poll failed.
 */
final class OltPoller
{
    /** Receive power outside this range is a sentinel ("no light", "not read"), not a real measurement. */
    private const RX_MIN_CENTI = -5000;

    private const RX_MAX_CENTI = 1000;

    public function __construct(
        private readonly SnmpClient $snmp,
        private readonly TenantCipher $cipher,
        private readonly EventPublisher $events,
        private readonly ClockInterface $clock,
    ) {}

    /** @return array{onus: int, online: int, offline: int, weak: int, events: int}|array{error: string} */
    public function poll(int $oltId): array
    {
        $db = DB::connection('tenant');
        $olt = $db->table('olts')->where('id', $oltId)->where('is_active', true)->first();
        if ($olt === null) {
            return ['error' => 'unknown or inactive OLT'];
        }
        try {
            $community = $this->cipher->decrypt((string) $olt->community_encrypted);
            $serials = $this->snmp->walk((string) $olt->host, (int) $olt->port, $community, (string) $olt->oid_serial);
            $status = $this->snmp->walk((string) $olt->host, (int) $olt->port, $community, (string) $olt->oid_status);
            $rx = $this->snmp->walk((string) $olt->host, (int) $olt->port, $community, (string) $olt->oid_rx);
            $names = $olt->oid_name === null ? [] : $this->snmp->walk((string) $olt->host, (int) $olt->port, $community, (string) $olt->oid_name);
        } catch (SnmpException $e) {
            $db->table('olts')->where('id', $oltId)->update(['status' => 'down', 'last_error' => mb_substr($e->getMessage(), 0, 160), 'last_polled_at' => $this->now(), 'updated_at' => $this->now()]);

            return ['error' => $e->getMessage()];
        }

        return $db->transaction(function () use ($db, $olt, $oltId, $serials, $status, $rx, $names): array {
            $now = $this->now();
            $known = $db->table('onus')->where('olt_id', $oltId)->get()->keyBy('index_key');
            $count = ['onus' => 0, 'online' => 0, 'offline' => 0, 'weak' => 0, 'events' => 0];
            $divisor = max(1, (int) $olt->rx_divisor);

            foreach ($serials as $index => $serial) {
                $index = (string) $index;
                $serial = strtoupper(mb_substr(trim((string) $serial), 0, 64));
                if ($serial === '') {
                    continue;
                }
                $online = isset($status[$index]) && (int) $status[$index] === (int) $olt->online_value;
                $centi = null;
                if ($online && isset($rx[$index]) && is_numeric($rx[$index])) {
                    $c = (int) round(((float) $rx[$index]) * 100 / $divisor);
                    $centi = $c >= self::RX_MIN_CENTI && $c <= self::RX_MAX_CENTI ? $c : null;
                }
                $signal = $centi === null ? 'none' : ($centi <= (int) $olt->weak_centi_dbm ? 'weak' : 'ok');
                $label = isset($names[$index]) ? mb_substr(trim((string) $names[$index]), 0, 120) : null;
                $prev = $known->get($index);

                if ($prev === null) {
                    $id = (int) $db->table('onus')->insertGetId([
                        'olt_id' => $oltId, 'index_key' => mb_substr($index, 0, 64), 'serial' => $serial, 'label' => $label === '' ? null : $label, 'status' => $online ? 'online' : 'offline',
                        'rx_centi_dbm' => $centi, 'signal' => $signal, 'last_seen_at' => $online ? $now : null, 'offline_since' => $online ? null : $now, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $count['events'] += $signal === 'weak' ? $this->emit('OnuWeakSignal', $id, $oltId, $centi) : 0; // a new ONU is quiet unless it is already weak
                } else {
                    $id = (int) $prev->id;
                    $wasOnline = $prev->status === 'online';
                    $db->table('onus')->where('id', $id)->update([
                        'serial' => $serial, 'label' => $label === '' ? $prev->label : ($label ?? $prev->label), 'status' => $online ? 'online' : 'offline', 'rx_centi_dbm' => $centi, 'signal' => $signal,
                        'last_seen_at' => $online ? $now : $prev->last_seen_at, 'offline_since' => $online ? null : ($wasOnline ? $now : $prev->offline_since), 'updated_at' => $now,
                    ]);
                    if ($wasOnline && ! $online) {
                        $count['events'] += $this->emit('OnuOffline', $id, $oltId, null);
                    } elseif (! $wasOnline && $online) {
                        $count['events'] += $this->emit('OnuRecovered', $id, $oltId, $centi);
                    }
                    if ($signal === 'weak' && $prev->signal !== 'weak') {
                        $count['events'] += $this->emit('OnuWeakSignal', $id, $oltId, $centi);
                    }
                }
                $count['onus']++;
                $count[$online ? 'online' : 'offline']++;
                $count['weak'] += $signal === 'weak' ? 1 : 0;
            }
            $db->table('olts')->where('id', $oltId)->update(['status' => 'up', 'last_error' => null, 'last_polled_at' => $now, 'updated_at' => $now]);

            return $count;
        });
    }

    /** @return array<int, array<string, int>|array<string, string>> keyed by OLT id */
    public function pollAll(): array
    {
        $out = [];
        foreach (DB::connection('tenant')->table('olts')->where('is_active', true)->pluck('id') as $id) {
            $out[(int) $id] = $this->poll((int) $id);
        }

        return $out;
    }

    private function emit(string $name, int $onuId, int $oltId, ?int $centi): int
    {
        $this->events->publish(new EventData($name, 'onu', $onuId, ['onu_id' => $onuId, 'olt_id' => $oltId, 'rx_centi_dbm' => $centi]));

        return 1;
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
