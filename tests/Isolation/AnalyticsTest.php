<?php

declare(strict_types=1);

use App\Domain\Accounting\Investments;
use App\Domain\Auth\Http\EnsureSessionIsValid;
use App\Domain\Auth\TenantUser;
use App\Domain\Auth\UserAdministration;
use App\Domain\Core\Customers;
use App\Domain\Payments\MoneyAccounts;
use App\Domain\Permissions\AccessDenied;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\PermissionResolver;
use App\Domain\Permissions\StepUp;
use App\Domain\Reports\Analytics;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

function anIn(Tenant $t, Closure $fn): mixed
{
    return app(TenantContext::class)->run($t->toCurrent(), $fn);
}

function anPay(int $customerId, int $amount, string $date, int $refunded = 0): void
{
    $k = bin2hex(random_bytes(6));
    DB::connection('tenant')->table('payments')->insert([
        'uuid' => (string) Str::uuid(), 'receipt_no' => 'R-'.$k, 'customer_id' => $customerId, 'amount_minor' => $amount, 'method' => 'cash', 'channel' => 'counter',
        'money_account_id' => 1, 'status' => 'completed', 'idempotency_key' => 'k-'.$k, 'received_at' => $date.' 10:00:00', 'business_date' => $date,
        'refunded_minor' => $refunded, 'created_at' => $date.' 10:00:00', 'updated_at' => $date.' 10:00:00',
    ]);
}

beforeEach(function () {
    config(['cache.default' => 'database']);
    app()->instance(ClockInterface::class, new MockClock('2026-12-07 08:00:00 UTC'));
    $this->t = app(TenantRegistrar::class)->register('AN', 'an-a', new ProvisioningInput('Boss', 'boss@an-a.test', Hash::make('correct-horse-battery')))->refresh();
    $this->owner = anIn($this->t, fn () => (int) TenantUser::query()->where('email', 'boss@an-a.test')->value('id'));
    anIn($this->t, function () {
        app(StepUp::class)->grant($this->owner);
        $this->c1 = app(Customers::class)->create($this->owner, ['name' => '=cmd Karim', 'phone' => '01712345678'])['id'];
        $this->c2 = app(Customers::class)->create($this->owner, ['name' => 'Rahim', 'phone' => '01712345679'])['id'];
        $db = DB::connection('tenant');
        $branch = (int) $db->table('branches')->value('id') ?: (int) $db->table('branches')->insertGetId(['code' => 'B1', 'name' => 'Main', 'created_at' => now(), 'updated_at' => now()]);
        $this->north = (int) $db->table('zones')->insertGetId(['branch_id' => $branch, 'code' => 'N', 'name' => 'North', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $db->table('customers')->where('id', $this->c2)->update(['zone_id' => $this->north]);
        anPay($this->c1, 100_000, '2026-11-03');
        anPay($this->c2, 50_000, '2026-12-05', 10_000);
    });
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('adds up money per month and per zone, net of refunds', function () {
    anIn($this->t, function () {
        $svc = app(Analytics::class);
        $all = $svc->report($this->owner, 'payments', '2026-10-01', '2026-12-07');
        expect($all['tiles'][0]['value'])->toBe(140_000)
            ->and($all['charts'][0]['points'])->toBe([['label' => '2026-10', 'values' => [0]], ['label' => '2026-11', 'values' => [100_000]], ['label' => '2026-12', 'values' => [40_000]]])
            ->and($all['table']['rows'])->toHaveCount(2);

        $north = $svc->report($this->owner, 'payments', '2026-10-01', '2026-12-07', $this->north);
        expect($north['tiles'][0]['value'])->toBe(40_000)->and($north['breakdowns'][2]['rows'])->toBe([['label' => 'North', 'value' => 40_000]]);

        // a short range is shown day by day
        expect($svc->report($this->owner, 'payments', '2026-12-04', '2026-12-06')['charts'][0]['points'])->toHaveCount(3);
        expect(fn () => $svc->report($this->owner, 'payments', '2026-12-09', '2026-12-01'))->toThrow(PermissionException::class)
            ->and(fn () => $svc->report($this->owner, 'payments', '2026-13-01', '2026-13-02'))->toThrow(PermissionException::class)
            ->and(fn () => $svc->report($this->owner, 'nothing', '2026-12-01', '2026-12-02'))->toThrow(PermissionException::class);
    });
});

it('builds every report and the dashboard overview', function () {
    anIn($this->t, function () {
        $svc = app(Analytics::class);
        expect($svc->modules($this->owner))->toHaveCount(10);
        foreach ($svc->modules($this->owner) as $module) {
            expect($svc->report($this->owner, $module, '2026-07-01', '2026-12-07'))->toHaveKeys(['tiles', 'charts', 'breakdowns', 'table']);
            expect($svc->report($this->owner, $module, '2026-12-01', '2026-12-07', $this->north))->toHaveKeys(['tiles']);
        }
        $overview = $svc->overview($this->owner);
        expect($overview['money']['points'])->toHaveCount(6)->and($overview['money']['points'][5]['values'])->toBe([40_000, 0])
            ->and($overview['growth']['points'][5]['values'])->toBe([2, 0]);
    });
});

it('gives the dashboard today\'s figures, net of refunds, and hides money from people without the right', function () {
    anIn($this->t, function () {
        $svc = app(Analytics::class);
        anPay($this->c1, 20_000, '2026-12-07');
        $g = $svc->glance($this->owner);
        // month = 40,000 (50,000 less 10,000 refund) + today's 20,000; last month's same days (1-7 Nov) hold the 3 Nov payment
        expect($g['money']['today'])->toBe(20_000)->and($g['money']['today_count'])->toBe(1)
            ->and($g['money']['month'])->toBe(60_000)->and($g['money']['last_month'])->toBe(100_000)
            ->and($g['money']['by_method'])->toBe([['label' => 'cash', 'value' => 60_000]])
            ->and($g['money']['daily']['points'])->toHaveCount(14)
            ->and($g['recent_payments'])->toHaveCount(3)
            ->and($g['customers'])->toHaveKeys(['active', 'expired', 'expire_7', 'limited'])
            ->and($g['dues'])->toBe(['outstanding' => 0, 'overdue_invoices' => 0]);

        $support = app(UserAdministration::class)->create($this->owner, 'Sup', 'sup2@an-a.test', 'support', 'temporary-pass-123')['id'];
        $limited = $svc->glance($support);
        expect($limited['money'])->toBeNull()->and($limited['dues'])->toBeNull()->and($limited['recent_payments'])->toBe([]);
    });
});

it('keeps money away from people without the right, and a zone person inside their zone', function () {
    anIn($this->t, function () {
        $users = app(UserAdministration::class);
        $svc = app(Analytics::class);
        $support = $users->create($this->owner, 'Sup', 'sup@an-a.test', 'support', 'temporary-pass-123')['id'];
        expect($svc->modules($support))->not->toContain('payments', 'expenses', 'payroll')
            ->and(fn () => $svc->report($support, 'payments', '2026-12-01', '2026-12-07'))->toThrow(AccessDenied::class);
        expect($svc->overview($support)['money'])->toBeNull();

        // limit that person to the North zone: only Rahim is theirs
        $db = DB::connection('tenant');
        $role = (int) $db->table('user_roles')->where('user_id', $support)->value('role_id');
        $db->table('user_scopes')->where('user_id', $support)->delete();
        $db->table('user_scopes')->insert(['user_id' => $support, 'role_id' => $role, 'scope_type' => 'zone', 'scope_id' => $this->north]);
        app(PermissionResolver::class)->forgetUser($support); // the profile is cached
        $report = $svc->report($support, 'customers', '2026-12-01', '2026-12-07');
        expect($report['tiles'][0]['value'])->toBe(1)->and($report['table']['rows'][0][1])->toBe('Rahim');
    });
});

it('serves the page, the dashboard graphs and a CSV that cannot run formulas', function () {
    $as = function () {
        $owner = anIn($this->t, fn () => TenantUser::query()->findOrFail($this->owner));

        return $this->actingAs($owner)->withSession([EnsureSessionIsValid::SESSION_TENANT => $this->t->uuid]);
    };
    $as()->get('http://an-a.isp.test/admin/analytics?module=payments')->assertOk()
        ->assertInertia(fn ($p) => $p->component('admin/Analytics')->where('report.tiles.0.value', 140_000));
    $as()->get('http://an-a.isp.test/dashboard')->assertOk()->assertInertia(fn ($p) => $p->has('overview.money.points', 6)->where('glance.money.month', 40_000)->has('network'));

    $csv = $as()->get('http://an-a.isp.test/admin/analytics/csv?module=customers&from=2026-12-01&to=2026-12-07')->assertOk()->streamedContent();
    expect($csv)->toContain("'=cmd Karim")->and($csv)->toContain('Code,Name,Zone,Joined,Status');
    $money = $as()->get('http://an-a.isp.test/admin/analytics/csv?module=payments&from=2026-12-01&to=2026-12-07')->streamedContent();
    expect($money)->toContain('500.00,100.00');
});

it('shows when problems come, who reports again and again, what technicians did and what was bought', function () {
    anIn($this->t, function () {
        $db = DB::connection('tenant');
        $tech = app(UserAdministration::class)->create($this->owner, 'Tipu', 'tipu@an-a.test', 'technician', 'temporary-pass-123')['id'];
        $ticket = fn (string $no, int $customer, string $at, ?string $closed) => $db->table('tickets')->insert([
            'ticket_no' => $no, 'customer_id' => $customer, 'subject' => 'No internet', 'body' => 'x', 'category' => 'no_internet', 'priority' => 'normal',
            'status' => $closed === null ? 'open' : 'closed', 'assigned_to' => $tech, 'assigned_at' => $at, 'source' => 'staff', 'created_at' => $at, 'closed_at' => $closed,
        ]);
        // Friday 4 December 2026, 20:30 UTC is Saturday 02:30 in Bangladesh
        $ticket('T-1', $this->c1, '2026-12-04 20:30:00', '2026-12-05 00:30:00');
        $ticket('T-2', $this->c1, '2026-12-06 04:00:00', null);
        $ticket('T-3', $this->c2, '2026-12-06 04:10:00', null);

        $svc = app(Analytics::class);
        $tickets = $svc->report($this->owner, 'tickets', '2026-12-01', '2026-12-07');
        expect($tickets['heatmap']['days'][0])->toBe('Saturday')
            ->and($tickets['heatmap']['values'][0][2])->toBe(1)      // Saturday 02:00
            ->and($tickets['heatmap']['values'][1][10])->toBe(2);    // Sunday 10:00
        $repeat = $tickets['breakdowns'][3]['rows'];
        expect($repeat)->toHaveCount(1)->and($repeat[0]['value'])->toBe(2);

        $work = $svc->report($this->owner, 'technicians', '2026-12-01', '2026-12-07');
        $row = collect($work['table']['rows'])->firstWhere(0, 'Tipu');
        expect($row)->toBe(['Tipu', 3, 1, 2, 4, 0]);

        $account = (int) $db->table('money_accounts')->value('id') ?: app(MoneyAccounts::class)->create($this->owner, 'DRW', 'Counter', 'cash_drawer');
        app(Investments::class)->create($this->owner, 'router', 'Core router', 2, 80_000, (int) (is_array($account) ? $account['id'] : $account), '2026-12-02', 'Dhaka Net', $this->north, null, null, null);
        $bought = $svc->report($this->owner, 'investments', '2026-12-01', '2026-12-07');
        expect($bought['tiles'][0]['value'])->toBe(80_000)->and($bought['breakdowns'][0]['rows'])->toBe([['label' => 'Router', 'value' => 80_000]])
            ->and($bought['table']['rows'][0][1])->toBe('Router');
    });
});
