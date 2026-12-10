<?php

declare(strict_types=1);

namespace App\Domain\Platform;

use App\Domain\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Psr\Clock\ClockInterface;
use Throwable;

/**
 * The last step of an ISP's life: after the retention period the closed account's database, files and keys are destroyed.
 * This cannot be undone, so it is never automatic. It needs the platform owner, a terminated ISP whose retention has run
 * out (not skippable), and the short name typed again. The platform's own records (the ISP's row, subscription, payments
 * and audit log) stay: they are our books, not the ISP's data.
 */
final class TenantPurge
{
    /** Shortest time a closed account's data is ever kept. */
    public const MIN_RETENTION_DAYS = 365;

    public function __construct(private readonly PlatformAudit $audit, private readonly ClockInterface $clock) {}

    public function retentionDays(): int
    {
        return max(self::MIN_RETENTION_DAYS, (int) config('tenancy.retention_days'));
    }

    /** First day the data may be destroyed, or null when the account is not closed. */
    public function eligibleOn(Tenant $t): ?CarbonImmutable
    {
        $closed = $t->getAttribute('terminated_at');

        return $t->status === 'terminated' && $closed !== null ? CarbonImmutable::parse((string) $closed)->addDays($this->retentionDays()) : null;
    }

    public function isDue(Tenant $t): bool
    {
        return $t->getAttribute('purged_at') === null && ($on = $this->eligibleOn($t)) !== null && $on->lte(CarbonImmutable::instance($this->clock->now()));
    }

    /** @return list<Tenant> closed accounts whose retention is over and whose data is still there */
    public function due(): array
    {
        return array_values(Tenant::query()->where('status', 'terminated')->whereNull('purged_at')->orderBy('terminated_at')->get()->filter(fn (Tenant $t): bool => $this->isDue($t))->all());
    }

    public function purge(int $platformUserId, int $tenantId, string $typedSlug, ?string $ip = null): void
    {
        $t = Tenant::query()->whereKey($tenantId)->first() ?? throw new LifecycleException('Unknown ISP.');
        if ($t->status !== 'terminated') {
            throw new LifecycleException('Only a closed account can be deleted.');
        }
        if ($t->getAttribute('purged_at') !== null) {
            throw new LifecycleException('This account\'s data is already deleted.');
        }
        if (! $this->isDue($t)) {
            throw new LifecycleException('The data must be kept until '.$this->eligibleOn($t)?->toDateString().'.');
        }
        if (! hash_equals($t->slug, trim($typedSlug))) {
            throw new LifecycleException('Type the ISP\'s short name exactly to confirm.');
        }
        $this->assertSafeNames($t);

        // claim first: of two admins clicking together only one gets past this line
        $claimed = Tenant::query()->whereKey($tenantId)->where('status', 'terminated')->whereNull('purged_at')
            ->update(['purged_at' => $this->now(), 'purged_by' => $platformUserId]) === 1;
        if (! $claimed) {
            throw new LifecycleException('This account changed while you were deleting it. Look again.');
        }

        try {
            $this->destroy($t);
        } catch (Throwable $e) {
            // every step can be repeated, so put the claim back and let someone try again
            Tenant::query()->whereKey($tenantId)->update(['purged_at' => null, 'purged_by' => null]);
            $this->audit->record($platformUserId, 'tenant.purge_failed', 'denied', $tenantId, ['error' => mb_substr($e->getMessage(), 0, 200)], $ip);
            throw new LifecycleException('The deletion did not finish; nothing was marked as done. Try again. ('.mb_substr($e->getMessage(), 0, 120).')');
        }
        $this->audit->record($platformUserId, 'tenant.purged', 'allowed', $tenantId, ['slug' => $t->slug, 'db' => $t->db_name], $ip);
    }

    private function destroy(Tenant $t): void
    {
        $central = DB::connection('central');
        $pdo = $central->getPdo();
        $central->statement('DROP DATABASE IF EXISTS `'.$t->db_name.'`');
        $central->statement('DROP USER IF EXISTS '.$pdo->quote($t->db_user).'@'.$pdo->quote((string) config('tenancy.db_user_host', '%')));
        $central->table('tenant_data_keys')->where('tenant_id', $t->id)->delete();
        $central->table('tenant_domains')->where('tenant_id', $t->id)->delete();
        File::deleteDirectory(storage_path('app/tenants/'.$t->uuid));
        File::deleteDirectory(storage_path('app/backups/'.$t->slug));
    }

    /** Names end up in DROP statements and paths: refuse anything that is not exactly what provisioning generates. */
    private function assertSafeNames(Tenant $t): void
    {
        $centralDb = (string) config('database.connections.central.database');
        if (preg_match('/^isp_t_[a-z0-9_]{1,55}$/', $t->db_name) !== 1 || $t->db_name === $centralDb
            || preg_match('/^u_[0-9a-f]{14}$/', $t->db_user) !== 1
            || preg_match('/^[0-9a-f-]{36}$/', $t->uuid) !== 1 || preg_match('/^[a-z0-9][a-z0-9-]{0,40}$/', $t->slug) !== 1) {
            throw new LifecycleException('This account\'s names look wrong; nothing was deleted.');
        }
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
