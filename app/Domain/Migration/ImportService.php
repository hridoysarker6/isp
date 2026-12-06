<?php

declare(strict_types=1);

namespace App\Domain\Migration;

use App\Domain\Core\NumberSequences;
use App\Domain\Core\PhoneNumber;
use App\Domain\Encryption\TenantCipher;
use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Settings\SettingsResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Psr\Clock\ClockInterface;
use stdClass;

/**
 * Spreadsheet import (docs/07): upload -> map columns -> dry-run report -> commit in chunks -> undo.
 * Re-running a commit never creates a row twice; nothing here sends an SMS or touches a router.
 */
final class ImportService
{
    public const FIELDS = ['name', 'phone', 'phone_alt', 'address', 'area', 'pppoe_username', 'pppoe_password', 'package', 'status', 'joined_at', 'balance', 'legacy_code'];

    private const SYNONYMS = [
        'name' => ['name', 'customer name', 'full name', 'নাম', 'গ্রাহকের নাম'],
        'phone' => ['phone', 'mobile', 'mobile no', 'contact', 'ফোন', 'মোবাইল'],
        'phone_alt' => ['phone2', 'alt phone', 'alternate phone', 'mobile 2'],
        'address' => ['address', 'ঠিকানা'],
        'area' => ['area', 'zone', 'এলাকা'],
        'pppoe_username' => ['username', 'user name', 'pppoe', 'pppoe username', 'user id', 'ইউজারনেম'],
        'pppoe_password' => ['password', 'pppoe password', 'পাসওয়ার্ড'],
        'package' => ['package', 'plan', 'profile', 'প্যাকেজ'],
        'status' => ['status', 'অবস্থা'],
        'joined_at' => ['join date', 'joined', 'joining date', 'created', 'connection date', 'যোগদান'],
        'balance' => ['due', 'balance', 'outstanding', 'বকেয়া', 'ব্যালেন্স'],
        'legacy_code' => ['id', 'customer id', 'client id', 'cid', 'আইডি'],
    ];

    private const STATUS_DEFAULT = [
        'active' => 'active', 'enabled' => 'active', 'running' => 'active', 'online' => 'active', 'সক্রিয়' => 'active',
        'inactive' => 'blocked', 'disabled' => 'blocked', 'suspended' => 'blocked', 'blocked' => 'blocked', 'expired' => 'blocked',
        'left' => 'left', 'terminated' => 'left', 'closed' => 'left', 'cancelled' => 'left', 'canceled' => 'left',
        'new' => 'new', 'pending' => 'new',
    ];

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly SourceReader $reader,
        private readonly NumberSequences $numbers,
        private readonly SettingsResolver $settings,
        private readonly TenantCipher $cipher,
        private readonly ClockInterface $clock,
    ) {}

    public function upload(int $actorId, string $path, string $filename): int
    {
        $this->authorizer->ensure($actorId, 'migration.run');
        $data = $this->reader->read($path, $filename);
        if ($data['rows'] === []) {
            throw new MigrationException('The file has headings but no data rows.');
        }
        $now = $this->now();

        return DB::connection('tenant')->transaction(function () use ($actorId, $filename, $data, $now): int {
            $id = (int) DB::connection('tenant')->table('migration_batches')->insertGetId([
                'uuid' => (string) Str::uuid(), 'filename' => mb_substr($filename, 0, 190), 'headers' => json_encode($data['headers'], JSON_UNESCAPED_UNICODE),
                'mapping' => json_encode(['columns' => $this->suggest($data['headers']), 'package_map' => (object) [], 'status_map' => (object) [], 'date_format' => 'dmy'], JSON_UNESCAPED_UNICODE),
                'row_count' => count($data['rows']), 'created_by' => $actorId, 'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach (array_chunk($data['rows'], 500, true) as $chunk) {
                $insert = [];
                foreach ($chunk as $line => $row) {
                    $insert[] = ['batch_id' => $id, 'row_no' => $line, 'raw' => json_encode($row, JSON_UNESCAPED_UNICODE)];
                }
                DB::connection('tenant')->table('migration_rows')->insert($insert);
            }
            $this->audit->record($actorId, 'migration.uploaded', 'allowed', 'migration_batch', $id, meta: ['rows' => count($data['rows'])]);

            return $id;
        });
    }

    /**
     * @param  array<string, string>  $columns  our field => file heading
     * @param  array<string, int>  $packageMap  file package text => package id
     * @param  array<string, string>  $statusMap  file status text => new|active|left|blocked
     */
    public function saveMapping(int $actorId, int $batchId, array $columns, array $packageMap, array $statusMap, string $dateFormat): void
    {
        $this->authorizer->ensure($actorId, 'migration.run');
        $batch = $this->batch($batchId);
        if ($batch->status === 'committed') {
            throw new MigrationException('This batch is already committed.');
        }
        $headers = json_decode((string) $batch->headers, true);
        foreach ($columns as $field => $heading) {
            if (! in_array($field, self::FIELDS, true) || ($heading !== '' && ! in_array($heading, $headers, true))) {
                throw new MigrationException("Cannot map {$field} to {$heading}.");
            }
        }
        foreach (['name', 'phone', 'package'] as $needed) {
            if (($columns[$needed] ?? '') === '') {
                throw new MigrationException("Map a column for {$needed}.");
            }
        }
        $columns = array_filter($columns, fn ($h): bool => $h !== '');
        DB::connection('tenant')->table('migration_batches')->where('id', $batchId)->update([
            'mapping' => json_encode(['columns' => $columns, 'package_map' => (object) $packageMap, 'status_map' => (object) $statusMap, 'date_format' => $dateFormat === 'mdy' ? 'mdy' : 'dmy'], JSON_UNESCAPED_UNICODE),
            'status' => 'uploaded', 'summary' => null, 'updated_at' => $this->now(),
        ]);
        DB::connection('tenant')->table('migration_rows')->where('batch_id', $batchId)->update(['status' => 'pending', 'normalized' => null, 'errors' => null, 'warnings' => null]);
    }

    /**
     * Dry run: validates every row, writes nothing but the report.
     *
     * @return array<string, mixed> the summary
     */
    public function check(int $actorId, int $batchId): array
    {
        $this->authorizer->ensure($actorId, 'migration.run');
        $batch = $this->batch($batchId);
        if ($batch->status === 'committed') {
            throw new MigrationException('This batch is already committed.');
        }
        $map = json_decode((string) $batch->mapping, true);
        $cols = $map['columns'];
        $db = DB::connection('tenant');
        $byKey = [];
        foreach ($db->table('packages')->whereNull('deleted_at')->get(['id', 'code', 'name']) as $p) {
            $byKey[mb_strtolower($p->code)] = (int) $p->id;
            $byKey[mb_strtolower($p->name)] = (int) $p->id;
        }
        $byId = $db->table('packages')->get(['id', 'type', 'is_active'])->keyBy('id');
        $taken = $db->table('connections')->whereNotNull('pppoe_username')->pluck('pppoe_username')->flip()->all();
        $seenUser = [];
        $seenPhone = [];
        $sum = ['total' => 0, 'valid' => 0, 'errors' => 0, 'warnings' => 0, 'due_minor' => 0, 'advance_minor' => 0, 'unmapped_packages' => [], 'unmapped_statuses' => [], 'by_package' => [], 'error_kinds' => []];

        $db->table('migration_rows')->where('batch_id', $batchId)->orderBy('row_no')->chunk(500, function ($rows) use (&$sum, &$seenUser, &$seenPhone, $taken, $map, $cols, $byKey, $byId, $db): void {
            $db->transaction(function () use ($rows, &$sum, &$seenUser, &$seenPhone, $taken, $map, $cols, $byKey, $byId, $db): void {
                foreach ($rows as $r) {
                    $raw = json_decode((string) $r->raw, true);
                    $get = fn (string $f): string => isset($cols[$f]) ? trim((string) ($raw[$cols[$f]] ?? '')) : '';
                    $err = [];
                    $warn = [];
                    $n = [];

                    $n['name'] = $get('name');
                    if ($n['name'] === '') {
                        $err[] = 'name_missing';
                    } elseif (Normalizer::looksBroken($n['name'])) {
                        $warn[] = 'name_looks_broken_encoding';
                    }

                    $n['phone'] = PhoneNumber::normalize($get('phone'));
                    if ($n['phone'] === null) {
                        $err[] = 'phone_invalid';
                    } elseif (isset($seenPhone[$n['phone']])) {
                        $warn[] = 'phone_shared_with_row_'.$seenPhone[$n['phone']];
                    } else {
                        $seenPhone[$n['phone']] = $r->row_no;
                    }
                    $altRaw = $get('phone_alt');
                    $n['phone_alt'] = $altRaw === '' ? null : PhoneNumber::normalize($altRaw);
                    if ($altRaw !== '' && $n['phone_alt'] === null) {
                        $warn[] = 'phone_alt_invalid';
                    }
                    $n['address'] = $get('address') ?: null;
                    $n['area'] = $get('area') ?: null;
                    $n['legacy_code'] = $get('legacy_code') ?: null;

                    $pkgText = $get('package');
                    $pkgId = isset($map['package_map'][$pkgText]) ? (int) $map['package_map'][$pkgText] : ($byKey[mb_strtolower($pkgText)] ?? null);
                    $pkg = $pkgId === null ? null : ($byId[$pkgId] ?? null);
                    if ($pkg === null || ! $pkg->is_active) {
                        $pkg = null;
                        $err[] = 'package_unmapped';
                        $sum['unmapped_packages'][$pkgText] = ($sum['unmapped_packages'][$pkgText] ?? 0) + 1;
                    } else {
                        $n['package_id'] = (int) $pkg->id;
                        $sum['by_package'][$pkg->id] = ($sum['by_package'][$pkg->id] ?? 0) + 1;
                    }

                    $user = mb_strtolower($get('pppoe_username'));
                    $n['pppoe_username'] = $user === '' ? null : $user;
                    $n['pppoe_password'] = $get('pppoe_password') ?: null;
                    if ($user === '') {
                        if ($pkg !== null && $pkg->type === 'pppoe') {
                            $err[] = 'username_missing';
                        }
                    } elseif (preg_match('/^[a-z0-9._@-]{1,60}$/', $user) !== 1) {
                        $err[] = 'username_invalid';
                    } elseif (isset($taken[$user])) {
                        $err[] = 'username_exists_in_system';
                    } elseif (isset($seenUser[$user])) {
                        $err[] = 'username_duplicate_of_row_'.$seenUser[$user];
                    } else {
                        $seenUser[$user] = $r->row_no;
                    }

                    $statusRaw = $get('status');
                    if (! isset($cols['status']) || $statusRaw === '') {
                        $n['status'] = 'active';
                    } else {
                        $n['status'] = $map['status_map'][$statusRaw] ?? self::STATUS_DEFAULT[mb_strtolower($statusRaw)] ?? null;
                        if ($n['status'] === null) {
                            $err[] = 'status_unmapped';
                            $sum['unmapped_statuses'][$statusRaw] = ($sum['unmapped_statuses'][$statusRaw] ?? 0) + 1;
                        }
                    }

                    $dateText = $get('joined_at');
                    $n['joined_at'] = $dateText === '' ? null : Normalizer::date($dateText, (string) $map['date_format']);
                    if ($dateText !== '' && $n['joined_at'] === null) {
                        $warn[] = 'date_unreadable';
                    }

                    $balText = $get('balance');
                    $balance = $balText === '' ? 0 : Normalizer::minor($balText);
                    if ($balance === null) {
                        $err[] = 'balance_invalid';
                        $balance = 0;
                    }
                    $n['balance_minor'] = $balance;

                    $ok = $err === [];
                    $sum['total']++;
                    $ok ? $sum['valid']++ : $sum['errors']++;
                    $sum['warnings'] += $warn === [] ? 0 : 1;
                    foreach ($err as $e) {
                        $kind = (string) preg_replace('/_row_\d+$/', '', $e);
                        $sum['error_kinds'][$kind] = ($sum['error_kinds'][$kind] ?? 0) + 1;
                    }
                    if ($ok) {
                        $balance > 0 ? $sum['due_minor'] += $balance : $sum['advance_minor'] += -$balance;
                    }
                    $db->table('migration_rows')->where('id', $r->id)->update([
                        'normalized' => json_encode($n, JSON_UNESCAPED_UNICODE), 'errors' => $err === [] ? null : json_encode($err),
                        'warnings' => $warn === [] ? null : json_encode($warn), 'status' => $ok ? 'valid' : 'error',
                    ]);
                }
            });
        });

        $db->table('migration_batches')->where('id', $batchId)->update(['status' => 'checked', 'summary' => json_encode($sum, JSON_UNESCAPED_UNICODE), 'updated_at' => $this->now()]);
        $this->audit->record($actorId, 'migration.checked', 'allowed', 'migration_batch', $batchId, meta: ['valid' => $sum['valid'], 'errors' => $sum['errors']]);

        return $sum;
    }

    /** @return array{imported: int, skipped: int} */
    public function commit(int $actorId, int $batchId, bool $allowPartial = false): array
    {
        $this->authorizer->ensure($actorId, 'migration.run');
        $batch = $this->batch($batchId);
        if ($batch->status !== 'checked' && $batch->status !== 'committed') {
            throw new MigrationException('Run the dry-run check before committing.');
        }
        $summary = json_decode((string) $batch->summary, true);
        if (! $allowPartial && ($summary['errors'] ?? 1) > 0) {
            throw new MigrationException('Fix the errors (or choose to skip the bad rows) before committing.');
        }
        $db = DB::connection('tenant');
        $billingType = (string) $this->settings->get('billing.type');
        $billingCycle = (string) $this->settings->get('billing.cycle');
        $billingDay = (int) $this->settings->get('billing.cycle_day');
        $billingMode = (string) $this->settings->get('billing.mode');
        $pkgs = $db->table('packages')->get(['id', 'type', 'billing_type_default'])->keyBy('id');
        $createdBy = (int) $batch->created_by;
        $imported = 0;
        $skipped = 0;

        // Chunked and restartable: only rows still 'valid' are touched, so a second run finishes what the first did not.
        while (true) {
            $rows = $db->table('migration_rows')->where('batch_id', $batchId)->where('status', 'valid')->orderBy('row_no')->limit(500)->get();
            if ($rows->isEmpty()) {
                break;
            }
            $db->transaction(function () use ($rows, $batchId, $db, $pkgs, $billingType, $billingCycle, $billingDay, $billingMode, $createdBy, &$imported, &$skipped): void {
                $names = $rows->map(fn ($r) => json_decode((string) $r->normalized, true)['pppoe_username'] ?? null)->filter()->values()->all();
                $taken = $names === [] ? [] : $db->table('connections')->whereIn('pppoe_username', $names)->pluck('pppoe_username')->flip()->all();
                foreach ($rows as $r) {
                    $n = json_decode((string) $r->normalized, true);
                    if (isset($n['pppoe_username']) && isset($taken[$n['pppoe_username']])) {
                        $db->table('migration_rows')->where('id', $r->id)->update(['status' => 'error', 'errors' => json_encode(['username_exists_in_system'])]);
                        $skipped++;

                        continue;
                    }
                    $now = $this->now();
                    $cid = (int) $db->table('customers')->insertGetId([
                        'uuid' => (string) Str::uuid(), 'code' => $this->numbers->next('customer'), 'name' => $n['name'], 'phone' => $n['phone'], 'phone_alt' => $n['phone_alt'],
                        'address' => $n['address'], 'area' => $n['area'], 'billing_mode' => $billingMode, 'status' => $n['status'],
                        'joined_at' => $n['joined_at'] ?? substr($now, 0, 10), 'left_at' => $n['status'] === 'left' ? substr($now, 0, 10) : null,
                        'tags' => json_encode([]), 'legacy_meta' => json_encode(['batch_id' => $batchId, 'row_no' => (int) $r->row_no, 'legacy_code' => $n['legacy_code']]),
                        'created_by' => $createdBy, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $db->table('customer_status_history')->insert(['customer_id' => $cid, 'from_status' => null, 'to_status' => $n['status'], 'reason' => 'migration batch '.$batchId, 'by_user' => null, 'created_at' => $now]);
                    $pkg = $pkgs[$n['package_id']];
                    $conn = (int) $db->table('connections')->insertGetId([
                        'uuid' => (string) Str::uuid(), 'customer_id' => $cid, 'type' => $pkg->type, 'package_id' => $pkg->id,
                        'pppoe_username' => $n['pppoe_username'],
                        'pppoe_password_encrypted' => $n['pppoe_password'] === null ? null : $this->cipher->encrypt($n['pppoe_password']),
                        'billing_type' => $pkg->billing_type_default ?? $billingType, 'billing_cycle' => $billingCycle, 'billing_day' => $billingDay,
                        'status' => match ($n['status']) {
                            'active' => 'active', 'left' => 'terminated', 'blocked' => 'paused', default => 'pending'
                        },
                        'activated_at' => $n['status'] === 'active' ? $now : null, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                    if ($n['balance_minor'] !== 0) {
                        $db->table('migration_balances')->insert(['batch_id' => $batchId, 'customer_id' => $cid, 'amount_minor' => $n['balance_minor'], 'created_at' => $now, 'updated_at' => $now]);
                    }
                    $db->table('migration_rows')->where('id', $r->id)->update(['status' => 'imported', 'customer_id' => $cid, 'connection_id' => $conn]);
                    $imported++;
                }
            });
        }
        $total = $db->table('migration_rows')->where('batch_id', $batchId)->where('status', 'imported')->count();
        $db->table('migration_batches')->where('id', $batchId)->update(['status' => 'committed', 'committed_at' => $this->now(), 'updated_at' => $this->now()]);
        $this->audit->record($actorId, 'migration.committed', 'allowed', 'migration_batch', $batchId, meta: ['imported_now' => $imported, 'imported_total' => $total, 'skipped' => $skipped]);

        return ['imported' => $imported, 'skipped' => $skipped];
    }

    /** Removes everything this batch created. Refused once the customers have gained anything the file did not give them. */
    public function undo(int $actorId, int $batchId): int
    {
        $this->authorizer->ensure($actorId, 'migration.run');
        $batch = $this->batch($batchId);
        if ($batch->status !== 'committed') {
            throw new MigrationException('Only a committed batch can be undone.');
        }
        $db = DB::connection('tenant');

        return $db->transaction(function () use ($db, $batchId, $actorId): int {
            $rows = $db->table('migration_rows')->where('batch_id', $batchId)->where('status', 'imported')->get(['customer_id', 'connection_id']);
            $cids = $rows->pluck('customer_id')->all();
            $conns = $rows->pluck('connection_id')->all();
            $reason = 'migration batch '.$batchId;
            foreach (array_chunk($cids, 1000) as $chunk) {
                $extraConn = $db->table('connections')->whereIn('customer_id', $chunk)->whereNotIn('id', $conns)->exists();
                $extraHistory = $db->table('customer_status_history')->whereIn('customer_id', $chunk)->where('reason', '!=', $reason)->exists();
                if ($extraConn || $extraHistory) {
                    throw new MigrationException('Some imported customers were changed after the import, so the batch cannot be undone safely.');
                }
            }
            foreach (array_chunk($cids, 1000) as $chunk) {
                $db->table('migration_balances')->where('batch_id', $batchId)->whereIn('customer_id', $chunk)->delete();
                $db->table('connections')->whereIn('customer_id', $chunk)->delete();
                $db->table('customer_status_history')->whereIn('customer_id', $chunk)->delete();
                $db->table('customers')->whereIn('id', $chunk)->delete();
            }
            $db->table('migration_rows')->where('batch_id', $batchId)->where('status', 'imported')->update(['status' => 'valid', 'customer_id' => null, 'connection_id' => null]);
            $db->table('migration_batches')->where('id', $batchId)->update(['status' => 'undone', 'undone_at' => $this->now(), 'updated_at' => $this->now()]);
            $this->audit->record($actorId, 'migration.undone', 'allowed', 'migration_batch', $batchId, meta: ['customers_removed' => count($cids)]);

            return count($cids);
        });
    }

    /** @return array<int, array<int, string>> CSV lines (header first) of every problem row, to fix in the source and re-upload. */
    public function errorRows(int $actorId, int $batchId): array
    {
        $this->authorizer->ensure($actorId, 'migration.run', readOnly: true);
        $batch = $this->batch($batchId);
        $headers = json_decode((string) $batch->headers, true);
        $out = [array_merge(['row', 'problems'], $headers)];
        foreach (DB::connection('tenant')->table('migration_rows')->where('batch_id', $batchId)->where('status', 'error')->orderBy('row_no')->cursor() as $r) {
            $raw = json_decode((string) $r->raw, true);
            $out[] = array_merge([(string) $r->row_no, implode('; ', json_decode((string) $r->errors, true) ?: [])], array_map(fn ($h): string => (string) ($raw[$h] ?? ''), $headers));
        }

        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    public function batches(int $actorId): array
    {
        $this->authorizer->ensure($actorId, 'migration.run', readOnly: true);

        return DB::connection('tenant')->table('migration_batches')->orderByDesc('id')->limit(30)->get()->map(fn ($b): array => [
            'id' => (int) $b->id, 'filename' => $b->filename, 'status' => $b->status, 'row_count' => (int) $b->row_count, 'created_at' => $b->created_at,
        ])->all();
    }

    /** @return array<string, mixed> */
    public function show(int $actorId, int $batchId): array
    {
        $this->authorizer->ensure($actorId, 'migration.run', readOnly: true);
        $b = $this->batch($batchId);
        $db = DB::connection('tenant');
        $sample = $db->table('migration_rows')->where('batch_id', $batchId)->orderBy('row_no')->limit(5)->get()->map(fn ($r): array => json_decode((string) $r->raw, true))->all();
        $problems = $db->table('migration_rows')->where('batch_id', $batchId)->where('status', 'error')->orderBy('row_no')->limit(50)->get()
            ->map(fn ($r): array => ['row' => (int) $r->row_no, 'errors' => json_decode((string) $r->errors, true)])->all();

        return [
            'id' => (int) $b->id, 'filename' => $b->filename, 'status' => $b->status, 'row_count' => (int) $b->row_count,
            'headers' => json_decode((string) $b->headers, true), 'mapping' => json_decode((string) $b->mapping, true),
            'summary' => $b->summary === null ? null : json_decode((string) $b->summary, true),
            'sample' => $sample, 'problems' => $problems, 'fields' => self::FIELDS,
        ];
    }

    /**
     * @param  array<int, string>  $headers
     * @return array<string, string>
     */
    private function suggest(array $headers): array
    {
        $out = [];
        foreach (self::SYNONYMS as $field => $names) {
            foreach ($headers as $h) {
                if (in_array(mb_strtolower($h), $names, true)) {
                    $out[$field] = $h;
                    break;
                }
            }
        }

        return $out;
    }

    private function batch(int $id): stdClass
    {
        return DB::connection('tenant')->table('migration_batches')->where('id', $id)->first() ?? throw new MigrationException('Unknown import batch.');
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
