<?php

declare(strict_types=1);

namespace App\Domain\Core;

use App\Domain\Permissions\AuditLogger;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\PermissionException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

/** Internet packages with a dated price history: a price change never rewrites what was already billed. */
final class Packages
{
    public const TYPES = ['pppoe', 'hotspot', 'static', 'corporate'];

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly AuditLogger $audit,
        private readonly ClockInterface $clock,
    ) {}

    public function create(int $actorId, string $code, string $name, string $type, int $downKbps, int $upKbps, int $priceMinor, ?int $validityDays = null, bool $vat = false): int
    {
        $this->authorizer->ensure($actorId, 'packages.manage');
        if (! in_array($type, self::TYPES, true)) {
            throw new PermissionException("Unknown package type {$type}.");
        }
        if ($priceMinor < 0 || $downKbps < 1 || $upKbps < 1) {
            throw new PermissionException('Speed and price must be positive.');
        }
        if (DB::connection('tenant')->table('packages')->where('code', $code)->exists()) {
            throw new PermissionException("Package {$code} already exists.");
        }
        $now = $this->now();

        return DB::connection('tenant')->transaction(function () use ($actorId, $code, $name, $type, $downKbps, $upKbps, $priceMinor, $validityDays, $vat, $now): int {
            $id = (int) DB::connection('tenant')->table('packages')->insertGetId([
                'code' => $code, 'name' => $name, 'type' => $type, 'speed_down_kbps' => $downKbps, 'speed_up_kbps' => $upKbps,
                'price_minor' => $priceMinor, 'validity_days' => $validityDays, 'vat_applicable' => $vat,
                'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::connection('tenant')->table('package_prices')->insert([
                'package_id' => $id, 'price_minor' => $priceMinor, 'effective_from' => substr($now, 0, 10), 'created_by' => $actorId,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->audit->record($actorId, 'package.created', 'allowed', 'package', $id, meta: ['code' => $code, 'price_minor' => $priceMinor]);

            return $id;
        });
    }

    /** New price from `$effectiveFrom` (today or later). The open price row is closed the day before. */
    public function changePrice(int $actorId, int $packageId, int $priceMinor, string $effectiveFrom): void
    {
        $this->authorizer->ensure($actorId, 'packages.manage');
        $today = substr($this->now(), 0, 10);
        if ($effectiveFrom < $today) {
            throw new PermissionException('A price cannot start in the past.');
        }
        if ($priceMinor < 0) {
            throw new PermissionException('Price must not be negative.');
        }
        DB::connection('tenant')->transaction(function () use ($actorId, $packageId, $priceMinor, $effectiveFrom, $today): void {
            $db = DB::connection('tenant');
            $db->table('packages')->where('id', $packageId)->lockForUpdate()->firstOrFail();
            // Any not-yet-started price after this date is replaced; the one in force ends the day before.
            $db->table('package_prices')->where('package_id', $packageId)->where('effective_from', '>=', $effectiveFrom)->delete();
            $db->table('package_prices')->where('package_id', $packageId)->whereNull('effective_to')
                ->update(['effective_to' => CarbonImmutable::parse($effectiveFrom)->subDay()->format('Y-m-d')]);
            $now = $this->now();
            $db->table('package_prices')->insert([
                'package_id' => $packageId, 'price_minor' => $priceMinor, 'effective_from' => $effectiveFrom,
                'created_by' => $actorId, 'created_at' => $now, 'updated_at' => $now,
            ]);
            if ($effectiveFrom <= $today) {
                $db->table('packages')->where('id', $packageId)->update(['price_minor' => $priceMinor, 'updated_at' => $now]);
            }
            $this->audit->record($actorId, 'package.price_changed', 'allowed', 'package', $packageId, meta: ['price_minor' => $priceMinor, 'from' => $effectiveFrom]);
        });
    }

    /** Price in force on a date (what an invoice for that day must use). */
    public function priceOn(int $packageId, string $date): int
    {
        $price = DB::connection('tenant')->table('package_prices')->where('package_id', $packageId)
            ->where('effective_from', '<=', $date)->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $date))
            ->orderByDesc('effective_from')->value('price_minor');
        if ($price === null) {
            throw new PermissionException('No price for that date.');
        }

        return (int) $price;
    }

    public function setActive(int $actorId, int $packageId, bool $active): void
    {
        $this->authorizer->ensure($actorId, 'packages.manage');
        DB::connection('tenant')->table('packages')->where('id', $packageId)->update(['is_active' => $active, 'updated_at' => $this->now()]);
        $this->audit->record($actorId, $active ? 'package.enabled' : 'package.disabled', 'allowed', 'package', $packageId);
    }

    /** @return array<int, array<string, mixed>> */
    public function list(int $actorId): array
    {
        $this->authorizer->ensure($actorId, 'packages.view', readOnly: true);
        $subs = DB::connection('tenant')->table('connections')->whereNotIn('status', ['terminated'])->selectRaw('package_id, count(*) c')->groupBy('package_id')->pluck('c', 'package_id');

        return DB::connection('tenant')->table('packages')->whereNull('deleted_at')->orderBy('type')->orderBy('speed_down_kbps')->get()->map(fn ($p): array => [
            'id' => (int) $p->id, 'code' => $p->code, 'name' => $p->name, 'type' => $p->type,
            'speed_down_kbps' => (int) $p->speed_down_kbps, 'speed_up_kbps' => (int) $p->speed_up_kbps,
            'price_minor' => (int) $p->price_minor, 'validity_days' => $p->validity_days === null ? null : (int) $p->validity_days,
            'is_active' => (bool) $p->is_active, 'connections' => (int) ($subs[$p->id] ?? 0),
        ])->values()->all();
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
