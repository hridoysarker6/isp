<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Provisioning\Steps;

use App\Domain\Saas\SaasPlan;
use App\Domain\Saas\SubscriptionService;
use App\Domain\Tenancy\Applications\ApplicationMailer;
use App\Domain\Tenancy\Applications\TenantApplication;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantDomain;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\ProvisioningStep;

/**
 * The last step for a tenant that came through the registration form: start its trial, close the application,
 * and tell the owner. A tenant created any other way (a test, `tenant:create`) has no application and is left as is.
 */
final class FinishApplication implements ProvisioningStep
{
    public function __construct(private readonly SubscriptionService $subscriptions, private readonly ApplicationMailer $mailer) {}

    public function name(): string
    {
        return 'finish_application';
    }

    public function run(Tenant $tenant, ProvisioningInput $input): void
    {
        $app = TenantApplication::query()->where('slug', $tenant->slug)->whereIn('status', ['approved', 'failed'])->first();
        if ($app === null) {
            return;
        }
        $app->forceFill(['tenant_id' => $tenant->id]); // the approval may not have saved the link yet
        $plan = SaasPlan::query()->where('is_active', true)->orderBy('price_minor')->orderBy('id')->first();
        $trialUntil = null;
        if ($plan !== null) {
            $sub = $this->subscriptions->start($tenant, $plan);
            $trialUntil = substr((string) $sub->current_period_end, 0, 10);
        }
        $app->forceFill(['status' => 'active'])->save();

        $domain = TenantDomain::query()->where('tenant_id', $tenant->id)->orderByDesc('is_primary')->value('domain');
        $scheme = parse_url((string) config('app.url'), PHP_URL_SCHEME) ?: 'http';
        $this->mailer->approved($app, $scheme.'://'.$domain.'/login', $trialUntil);
    }
}
