<?php

declare(strict_types=1);

use App\Domain\Platform\PlatformUser;
use App\Domain\Saas\SaasPlan;
use App\Domain\Saas\SaasSubscription;
use App\Domain\Saas\SubscriptionService;
use App\Domain\Saas\UsageAlerts;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

beforeEach(function () {
    config(['cache.default' => 'database', 'tenancy.central_host' => 'admin.isp.test']);
    app()->instance(ClockInterface::class, new MockClock('2026-12-15 08:00:00 UTC'));
    $this->t = app(TenantRegistrar::class)->register('UA', 'ua-a', new ProvisioningInput('Boss', 'boss@ua-a.test', Hash::make('correct-horse-battery')))->refresh();
    $this->support = PlatformUser::query()->create(['name' => 'Support', 'email' => 'support@ua.test', 'role' => 'support', 'password' => 'platform-pass-12345', 'status' => 'active']);
    $this->code = 'ua-'.uniqid();
    $this->plan = SaasPlan::query()->create(['code' => $this->code, 'name' => 'Tiny', 'price_minor' => 100000, 'billing_period' => 'monthly', 'included_customers' => 100, 'limits' => ['staff' => 50, 'routers' => 2, 'sms' => 10]]);
    app(SubscriptionService::class)->start($this->t, $this->plan);
    $this->c = fn (string $p = '') => 'http://admin.isp.test/'.ltrim($p, '/');
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->table('saas_usage_snapshots')->where('tenant_id', $this->t->id)->delete();
    SaasSubscription::query()->where('tenant_id', $this->t->id)->delete();
    SaasPlan::query()->where('code', $this->code)->delete();
    PlatformUser::query()->where('email', 'like', '%@ua.test')->delete();
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

function uaSnap(int $staff, int $customers, int $sms, int $routers): stdClass
{
    return (object) ['staff_users' => $staff, 'active_customers' => $customers, 'sms_sent' => $sms, 'routers' => $routers];
}

it('grades each meter: ok below 80%, warn from 80%, full at the limit, customers go "over" not "full"', function () {
    $m = collect(app(UsageAlerts::class)->meters(['staff' => 10, 'routers' => 5, 'sms' => 1000], 200, uaSnap(8, 200, 100, 5)))->keyBy('key');
    expect($m['staff']['level'])->toBe('warn')->and($m['staff']['pct'])->toBe(80)
        ->and($m['routers']['level'])->toBe('full')
        ->and($m['sms']['level'])->toBe('ok')
        ->and($m['customers']['level'])->toBe('over');
    // a limit that is not set (or zero) gives no meter at all
    expect(app(UsageAlerts::class)->meters(['staff' => 0], 0, uaSnap(3, 3, 3, 3)))->toBe([])
        ->and(app(UsageAlerts::class)->meters(null, 100, null))->toBe([]);
    $just = app(UsageAlerts::class)->meters(['staff' => 100], 0, uaSnap(79, 0, 0, 0));
    expect($just[0]['level'])->toBe('ok');
});

it('snapshots staff, routers and this month\'s sent SMS for the ISP', function () {
    app(TenantContext::class)->run($this->t->toCurrent(), function () {
        $db = DB::connection('tenant');
        foreach (['R1', 'R2'] as $n) {
            $db->table('routers')->insert(['name' => $n, 'host' => '10.0.0.'.strlen($n), 'created_at' => now(), 'updated_at' => now()]);
        }
        $sms = fn (string $status, string $sentAt) => $db->table('sms_messages')->insert(['to_msisdn' => '8801700000000', 'body' => 'x', 'status' => $status, 'send_after' => $sentAt, 'sent_at' => $sentAt, 'created_at' => $sentAt]);
        $sms('sent', '2026-12-03 05:00:00');
        $sms('sent', '2026-12-14 05:00:00');
        $sms('sent', '2026-11-30 18:30:00'); // 00:30 on 1 Dec in Dhaka (UTC+6): counts
        $sms('sent', '2026-11-30 17:30:00'); // 23:30 on 30 Nov in Dhaka: last month
        $sms('failed', '2026-12-10 05:00:00');
    });
    $this->artisan('saas:snapshot')->assertSuccessful();
    $s = DB::connection('central')->table('saas_usage_snapshots')->where('tenant_id', $this->t->id)->first();
    expect((int) $s->routers)->toBe(2)->and((int) $s->sms_sent)->toBe(3)->and((int) $s->staff_users)->toBe(1)->and((int) $s->active_customers)->toBe(0);
});

it('lists ISPs near a limit for platform staff, and nobody else', function () {
    DB::connection('central')->table('saas_usage_snapshots')->insert(['tenant_id' => $this->t->id, 'snap_date' => '2026-12-15', 'staff_users' => 1, 'active_customers' => 10, 'total_customers' => 12, 'sms_sent' => 3, 'routers' => 2, 'created_at' => now()]);
    $this->get(($this->c)('usage'))->assertRedirect();
    $this->actingAs($this->support, 'platform')->get(($this->c)('usage'))->assertOk()->assertInertia(fn (Assert $p) => $p->component('central/Usage')
        ->where('rows', fn ($rows) => collect($rows)->contains(fn ($r) => $r['id'] === $this->t->id && collect($r['meters'])->firstWhere('key', 'routers')['level'] === 'full')));

    // back under 80% everywhere: the ISP drops off the list
    DB::connection('central')->table('saas_usage_snapshots')->where('tenant_id', $this->t->id)->update(['routers' => 1]);
    $this->actingAs($this->support, 'platform')->get(($this->c)('usage'))->assertInertia(fn (Assert $p) => $p
        ->where('rows', fn ($rows) => ! collect($rows)->contains(fn ($r) => $r['id'] === $this->t->id)));
});

it('shows the meters on the ISP page', function () {
    DB::connection('central')->table('saas_usage_snapshots')->insert(['tenant_id' => $this->t->id, 'snap_date' => '2026-12-15', 'staff_users' => 1, 'active_customers' => 120, 'total_customers' => 130, 'sms_sent' => 9, 'routers' => 1, 'created_at' => now()]);
    $this->actingAs($this->support, 'platform')->get(($this->c)("tenants/{$this->t->id}"))->assertOk()->assertInertia(fn (Assert $p) => $p->component('central/TenantShow')
        ->where('meters', fn ($m) => collect($m)->firstWhere('key', 'customers')['level'] === 'over' && collect($m)->firstWhere('key', 'sms')['level'] === 'warn'));
});
