<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Applications;

use App\Domain\Platform\PlatformAudit;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\ProvisioningRun;
use App\Domain\Tenancy\Provisioning\ProvisionTenantJob;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * An ISP registers, confirms its email, and waits. Only a platform admin's approval creates the real tenant
 * (database, domain, owner account); until then nothing about it exists outside this table.
 */
final class ApplicationService
{
    /** Names that would clash with our own hosts or look official. */
    public const RESERVED = ['admin', 'www', 'api', 'app', 'mail', 'smtp', 'ftp', 'vpn', 'ns1', 'ns2', 'support', 'help', 'billing', 'status', 'root', 'demo', 'test', 'staging', 'portal', 'pay', 'cdn', 'static', 'assets', 'blog', 'docs', 'register', 'login'];

    public function __construct(
        private readonly TenantRegistrar $registrar,
        private readonly PlatformAudit $audit,
        private readonly ApplicationMailer $mailer,
    ) {}

    /** Null when the slug can be used, otherwise the reason (a lang key). */
    public function slugProblem(string $slug): ?string
    {
        if (preg_match('/^[a-z][a-z0-9-]{1,28}[a-z0-9]$/', $slug) !== 1 || str_contains($slug, '--')) {
            return 'invalid';
        }
        if (in_array($slug, self::RESERVED, true)) {
            return 'reserved';
        }
        $db = DB::connection('central');
        $taken = $db->table('tenants')->where('slug', $slug)->exists()
            || $db->table('tenant_applications')->where('slug', $slug)->whereIn('status', ['pending_email', 'pending_review', 'approved', 'active'])->exists();

        return $taken ? 'taken' : null;
    }

    /** @param  array{isp_name: string, slug: string, owner_name: string, owner_phone: string, owner_email: string, password: string}  $in */
    public function submit(array $in, ?string $ip): TenantApplication
    {
        if (($problem = $this->slugProblem($in['slug'])) !== null) {
            throw new InvalidArgumentException($problem);
        }
        $email = Str::lower(trim($in['owner_email']));
        // One open application per email: a second try replaces nothing, it is told to check the first mail.
        if (DB::connection('central')->table('tenant_applications')->where('owner_email', $email)->whereIn('status', ['pending_email', 'pending_review', 'approved'])->exists()) {
            throw new InvalidArgumentException('email_in_use');
        }

        $token = Str::random(48);
        $app = TenantApplication::query()->create([
            'uuid' => (string) Str::uuid(), 'isp_name' => trim($in['isp_name']), 'slug' => $in['slug'], 'owner_name' => trim($in['owner_name']),
            'owner_phone' => trim($in['owner_phone']), 'owner_email' => $email, 'password_hash' => Hash::make($in['password']),
            'status' => 'pending_email', 'email_token_hash' => hash('sha256', $token), 'ip' => $ip,
        ]);
        $this->mailer->verify($app, $token);

        return $app;
    }

    /** The link in the email. Returns the application, or null for a bad/used token. */
    public function verifyEmail(string $token): ?TenantApplication
    {
        $app = TenantApplication::query()->where('email_token_hash', hash('sha256', $token))->where('status', 'pending_email')->first();
        if ($app === null || $app->created_at === null || $app->created_at->lt(now()->subDays(3))) {
            return null;
        }
        $app->forceFill(['status' => 'pending_review', 'email_verified_at' => now()->utc(), 'email_token_hash' => null])->save();

        return $app;
    }

    public function approve(TenantApplication $app, int $platformUserId, ?string $ip): Tenant
    {
        if ($app->status !== 'pending_review') {
            throw new InvalidArgumentException('not_reviewable');
        }
        if (($problem = $this->slugProblemForApproval($app)) !== null) {
            throw new InvalidArgumentException($problem);
        }
        // Marked approved first: provisioning may run at once (a sync queue) and its last step looks the application up by slug.
        $app->forceFill(['status' => 'approved', 'reviewed_by' => $platformUserId, 'reviewed_at' => now()->utc()])->save();
        try {
            $tenant = $this->registrar->register($app->isp_name, $app->slug, new ProvisioningInput($app->owner_name, $app->owner_email, $app->password_hash, $app->owner_phone));
        } catch (\Throwable $e) {
            $app->forceFill(['status' => 'pending_review', 'reviewed_by' => null, 'reviewed_at' => null])->save();

            throw $e;
        }
        TenantApplication::query()->whereKey($app->id)->update(['tenant_id' => $tenant->id]); // not save(): the step may already have set "active"
        $app->refresh();
        $this->audit->record($platformUserId, 'tenant_application.approved', 'allowed', $tenant->id, ['application' => $app->id, 'slug' => $app->slug], $ip);

        return $tenant;
    }

    public function reject(TenantApplication $app, int $platformUserId, string $reason, ?string $ip): void
    {
        if ($app->status !== 'pending_review') {
            throw new InvalidArgumentException('not_reviewable');
        }
        $app->forceFill(['status' => 'rejected', 'reviewed_by' => $platformUserId, 'reviewed_at' => now()->utc(), 'reject_reason' => mb_substr($reason, 0, 255)])->save();
        $this->audit->record($platformUserId, 'tenant_application.rejected', 'allowed', null, ['application' => $app->id, 'reason' => $reason], $ip);
        $this->mailer->rejected($app);
    }

    /** Provisioning failed on some step: run it again; finished steps are skipped. */
    public function retry(TenantApplication $app, int $platformUserId, ?string $ip): void
    {
        if ($app->tenant_id === null || ! in_array($app->status, ['approved', 'failed'], true)) {
            throw new InvalidArgumentException('not_retryable');
        }
        $app->forceFill(['status' => 'approved'])->save();
        ProvisionTenantJob::dispatch((int) $app->tenant_id, new ProvisioningInput($app->owner_name, $app->owner_email, $app->password_hash, $app->owner_phone));
        $this->audit->record($platformUserId, 'tenant_application.retry', 'allowed', (int) $app->tenant_id, ['application' => $app->id], $ip);
    }

    /**
     * What the admin page shows while provisioning runs.
     *
     * @return list<array{step: string, status: string, error: ?string}>
     */
    public function progress(TenantApplication $app): array
    {
        if ($app->tenant_id === null) {
            return [];
        }

        return array_values(ProvisioningRun::query()->where('tenant_id', $app->tenant_id)->orderBy('id')->get()
            ->map(fn (ProvisioningRun $r): array => ['step' => (string) $r->step, 'status' => (string) $r->status, 'error' => $r->error])->all());
    }

    /** Another application or tenant may have taken the slug while this one waited. */
    private function slugProblemForApproval(TenantApplication $app): ?string
    {
        $db = DB::connection('central');
        if ($db->table('tenants')->where('slug', $app->slug)->exists()) {
            return 'taken';
        }

        return $db->table('tenant_applications')->where('slug', $app->slug)->where('id', '!=', $app->id)->whereIn('status', ['approved', 'active'])->exists() ? 'taken' : null;
    }
}
