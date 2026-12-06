<?php

declare(strict_types=1);

use App\Domain\Platform\PlatformUser;
use App\Domain\Saas\SaasPlan;
use App\Domain\Saas\SaasSubscription;
use App\Domain\Saas\SubscriptionService;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

beforeEach(function () {
    config(['cache.default' => 'database', 'tenancy.central_host' => 'admin.isp.test']);
    app()->instance(ClockInterface::class, new MockClock('2026-12-06 08:00:00 UTC'));
    $this->t = app(TenantRegistrar::class)->register('PD-A', 'pd-a', new ProvisioningInput('Boss', 'boss@pd-a.test', Hash::make('correct-horse-battery')))->refresh();
    $mk = fn (string $role) => PlatformUser::query()->create(['name' => ucfirst($role), 'email' => "{$role}@pd.test", 'role' => $role, 'password' => 'platform-pass-12345', 'status' => 'active']);
    $this->owner = $mk('owner');
    $this->support = $mk('support');
    $this->billing = $mk('billing');
    $this->codes = ['pd-'.uniqid(), 'pd-'.uniqid()];
    $this->c = fn (string $p = '') => 'http://admin.isp.test/'.ltrim($p, '/');
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->table('platform_audit_logs')->delete();
    SaasSubscription::query()->where('tenant_id', $this->t->id)->delete();
    SaasPlan::query()->whereIn('code', $this->codes)->delete();
    PlatformUser::query()->whereIn('email', ['owner@pd.test', 'support@pd.test', 'billing@pd.test'])->delete();
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('shows the platform dashboard to any platform staff, and to nobody else', function () {
    $this->get(($this->c)('dashboard'))->assertRedirect(($this->c)('login'));

    foreach (['support', 'billing', 'owner'] as $who) {
        $this->actingAs($this->{$who}, 'platform')->get(($this->c)('dashboard'))->assertOk()->assertInertia(fn ($p) => $p->component('central/Dashboard')
            ->has('tenants.total')->has('mrr_minor')->has('usage.active_customers')->has('trend')->has('attention')->has('applications.pending')->has('health.failed_jobs')->has('activity'));
    }
});

it('counts a paying ISP in the monthly revenue, a yearly plan as a twelfth', function () {
    $monthly = SaasPlan::query()->create(['code' => $this->codes[0], 'name' => 'M', 'price_minor' => 100000, 'billing_period' => 'monthly']);
    $before = $this->actingAs($this->owner, 'platform')->get(($this->c)('dashboard'))->viewData('page')['props']['mrr_minor'];

    $subs = app(SubscriptionService::class);
    $sub = $subs->start($this->t, $monthly);
    $subs->markPaid($sub, CarbonImmutable::parse('2026-12-20'));
    $mrr = fn () => $this->actingAs($this->owner, 'platform')->get(($this->c)('dashboard'))->viewData('page')['props']['mrr_minor'];
    expect($mrr() - $before)->toBe(100000);

    $yearly = SaasPlan::query()->create(['code' => $this->codes[1], 'name' => 'Y', 'price_minor' => 1200001, 'billing_period' => 'yearly']);
    $subs->changePlan($sub->refresh(), $yearly);
    expect($mrr() - $before)->toBe(100000); // 1200001 div 12, never a fraction of a poisha

    // paid until the 10th: due inside a week, so it is listed for a nudge
    $subs->markPaid($sub->refresh(), CarbonImmutable::parse('2026-12-10'));
    $page = $this->actingAs($this->owner, 'platform')->get(($this->c)('dashboard'))->viewData('page')['props'];
    expect(collect($page['attention'])->pluck('id')->all())->toContain($this->t->id);
});

it('lets billing staff manage plans, and keeps a plan code fixed once made', function () {
    $body = ['code' => $this->codes[0], 'name' => 'Starter', 'price_minor' => 50000, 'billing_period' => 'monthly', 'included_customers' => 100, 'extra_customer_price_minor' => 500, 'limits' => ['staff' => 3, 'routers' => '', 'sms' => 500], 'is_active' => true];

    $this->actingAs($this->support, 'platform')->get(($this->c)('plans'))->assertForbidden();
    $this->actingAs($this->support, 'platform')->post(($this->c)('plans'), $body)->assertForbidden();

    $this->actingAs($this->billing, 'platform')->post(($this->c)('plans'), $body)->assertSessionHasNoErrors();
    $plan = SaasPlan::query()->where('code', $this->codes[0])->firstOrFail();
    expect($plan->limits)->toEqual(['staff' => 3, 'sms' => 500]); // an empty limit means no limit, so it is not stored

    $this->actingAs($this->billing, 'platform')->post(($this->c)('plans'), $body)->assertSessionHasErrors('code');
    $this->actingAs($this->billing, 'platform')->post(($this->c)('plans'), [...$body, 'code' => 'Bad Code!'])->assertSessionHasErrors('code');

    $this->actingAs($this->billing, 'platform')->put(($this->c)("plans/{$plan->id}"), [...$body, 'code' => 'other-code', 'price_minor' => 60000, 'is_active' => false])->assertSessionHasNoErrors();
    $plan->refresh();
    expect($plan->code)->toBe($this->codes[0])->and((int) $plan->price_minor)->toBe(60000)->and($plan->is_active)->toBeFalse();

    $this->actingAs($this->billing, 'platform')->get(($this->c)('plans'))->assertOk()->assertInertia(fn ($p) => $p->component('central/Plans')->has('plans'));
});

it('changes an ISP\'s plan and cancels it, only for billing staff, and writes both to the audit log', function () {
    $a = SaasPlan::query()->create(['code' => $this->codes[0], 'name' => 'A', 'price_minor' => 100]);
    $b = SaasPlan::query()->create(['code' => $this->codes[1], 'name' => 'B', 'price_minor' => 200, 'is_active' => false]);
    app(SubscriptionService::class)->start($this->t, $a);
    $id = $this->t->id;

    $this->actingAs($this->support, 'platform')->post(($this->c)("tenants/{$id}/plan"), ['plan_id' => $a->id])->assertForbidden();
    $this->actingAs($this->support, 'platform')->post(($this->c)("tenants/{$id}/cancel"))->assertForbidden();

    // a plan that is not on sale cannot be handed out
    $this->actingAs($this->billing, 'platform')->post(($this->c)("tenants/{$id}/plan"), ['plan_id' => $b->id])->assertNotFound();
    $b->forceFill(['is_active' => true])->save();
    $this->actingAs($this->billing, 'platform')->post(($this->c)("tenants/{$id}/plan"), ['plan_id' => $b->id])->assertSessionHasNoErrors();
    expect(SaasSubscription::query()->where('tenant_id', $id)->value('plan_id'))->toBe($b->id);

    $this->actingAs($this->billing, 'platform')->post(($this->c)("tenants/{$id}/cancel"))->assertSessionHasNoErrors();
    expect(SaasSubscription::query()->where('tenant_id', $id)->value('status'))->toBe('canceled')
        ->and(Tenant::query()->whereKey($id)->value('status'))->toBe('readonly');

    $actions = DB::connection('central')->table('platform_audit_logs')->where('tenant_id', $id)->pluck('action')->all();
    expect($actions)->toContain('saas.change_plan')->toContain('saas.cancel');
});

it('shows the platform audit log to the owner only', function () {
    DB::connection('central')->table('platform_audit_logs')->insert(['platform_user_id' => $this->owner->id, 'tenant_id' => $this->t->id, 'action' => 'saas.mark_paid', 'result' => 'allowed', 'created_at' => '2026-12-06 08:00:00']);

    $this->actingAs($this->support, 'platform')->get(($this->c)('audit'))->assertForbidden();
    $this->actingAs($this->billing, 'platform')->get(($this->c)('audit'))->assertForbidden();
    $this->actingAs($this->owner, 'platform')->get(($this->c)('audit?action=mark_paid'))->assertOk()
        ->assertInertia(fn ($p) => $p->component('central/Audit')->where('rows.data.0.action', 'saas.mark_paid')->where('rows.data.0.tenant', 'PD-A'));
    $this->actingAs($this->owner, 'platform')->get(($this->c)('audit?result=denied'))->assertOk()->assertInertia(fn ($p) => $p->where('rows.data', []));
});
