<?php

declare(strict_types=1);

use App\Domain\Platform\PlatformUser;
use App\Domain\Saas\SaasPlan;
use App\Domain\Saas\SaasSubscription;
use App\Domain\Saas\SubscriptionService;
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
    $this->a = app(TenantRegistrar::class)->register('PH-A', 'ph-a', new ProvisioningInput('Boss', 'boss@ph-a.test', Hash::make('correct-horse-battery')))->refresh();
    $this->b = app(TenantRegistrar::class)->register('PH-B', 'ph-b', new ProvisioningInput('Boss', 'boss@ph-b.test', Hash::make('correct-horse-battery')))->refresh();
    $mk = fn (string $role) => PlatformUser::query()->create(['name' => ucfirst($role), 'email' => "{$role}@ph.test", 'role' => $role, 'password' => 'platform-pass-12345', 'status' => 'active']);
    $this->support = $mk('support');
    $this->billing = $mk('billing');
    $this->code = 'ph-'.uniqid();
    $this->plan = SaasPlan::query()->create(['code' => $this->code, 'name' => 'Std', 'price_minor' => 100000, 'billing_period' => 'monthly']);
    $subs = app(SubscriptionService::class);
    $this->subA = $subs->start($this->a, $this->plan);
    $this->subB = $subs->start($this->b, $this->plan);
    $this->c = fn (string $p = '') => 'http://admin.isp.test/'.ltrim($p, '/');
    $subs->recordPayment($this->subA, 100000, 'bkash', 'TX-1', 1, $this->billing->id);
    $subs->recordPayment($this->subA, 250000, 'bank', '=HYPERLINK("x")', 2, $this->billing->id, 'two months');
    $subs->recordPayment($this->subB, 100000, 'cash', null, 1, $this->billing->id);
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->table('platform_audit_logs')->delete();
    foreach ([$this->a, $this->b] as $t) {
        DB::connection('central')->table('saas_payments')->where('tenant_id', $t->id)->delete();
        SaasSubscription::query()->where('tenant_id', $t->id)->delete();
    }
    SaasPlan::query()->where('code', $this->code)->delete();
    PlatformUser::query()->where('email', 'like', '%@ph.test')->delete();
    foreach ([$this->a, $this->b] as $t) {
        DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$t->db_name.'`');
        DB::connection('central')->statement("DROP USER IF EXISTS '{$t->db_user}'@'%'");
    }
});

it('lists every payment newest first with a total, and filters by ISP, method and date', function () {
    $this->actingAs($this->support, 'platform')->get(($this->c)('payments'))->assertOk()->assertInertia(fn (Assert $p) => $p->component('central/Payments')
        ->where('totals.count', 3)->where('totals.amount_minor', 450000)
        ->where('rows.0.tenant', 'PH-B')->where('rows.0.number', fn ($n) => preg_match('/^SP-\d{6}$/', $n) === 1));

    $this->actingAs($this->support, 'platform')->get(($this->c)("payments?tenant={$this->a->id}"))->assertInertia(fn (Assert $p) => $p
        ->where('totals.count', 2)->where('totals.amount_minor', 350000)->has('rows', 2));
    $this->actingAs($this->support, 'platform')->get(($this->c)('payments?method=cash'))->assertInertia(fn (Assert $p) => $p->where('totals.count', 1));
    $this->actingAs($this->support, 'platform')->get(($this->c)('payments?from=2026-12-16'))->assertInertia(fn (Assert $p) => $p->where('totals.count', 0));
    $this->actingAs($this->support, 'platform')->get(($this->c)('payments?from=2026-12-15&to=2026-12-15'))->assertInertia(fn (Assert $p) => $p->where('totals.count', 3));
    // junk filters are ignored, not an error
    $this->actingAs($this->support, 'platform')->get(($this->c)('payments?from=not-a-date&method=gold'))->assertOk()->assertInertia(fn (Assert $p) => $p->where('totals.count', 3));
});

it('opens one receipt, and 404s on an unknown one', function () {
    $id = (int) DB::connection('central')->table('saas_payments')->where('tenant_id', $this->a->id)->orderBy('id')->value('id');
    $this->actingAs($this->support, 'platform')->get(($this->c)("payments/{$id}"))->assertOk()->assertInertia(fn (Assert $p) => $p->component('central/PaymentReceipt')
        ->where('payment.tenant', 'PH-A')->where('payment.reference', 'TX-1')->where('payment.amount_minor', 100000)->where('payment.plan', 'Std'));
    $this->actingAs($this->support, 'platform')->get(($this->c)('payments/999999'))->assertNotFound();
});

it('keeps it to signed-in platform staff', function () {
    $this->get(($this->c)('payments'))->assertRedirect();
    $this->get(($this->c)('payments.csv'))->assertRedirect();
});

it('exports CSV with formula text defused, and writes the export to the audit log', function () {
    $r = $this->actingAs($this->billing, 'platform')->get(($this->c)("payments.csv?tenant={$this->a->id}"));
    $r->assertOk();
    $body = $r->streamedContent();
    expect($body)->toContain('receipt,recorded_at_utc,isp')->toContain('PH-A')->not->toContain('PH-B')
        ->and($body)->toContain("'=HYPERLINK")
        ->and(str_contains($body, ',=HYPERLINK'))->toBeFalse()
        ->and($body)->toContain('2500');
    expect(DB::connection('central')->table('platform_audit_logs')->where('action', 'saas.payments_exported')->where('tenant_id', $this->a->id)->count())->toBe(1);
});
