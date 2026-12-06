<?php

declare(strict_types=1);

use App\Domain\Auth\Http\EnsureSessionIsValid;
use App\Domain\Auth\TenantUser;
use App\Domain\Permissions\AccessDenied;
use App\Domain\Permissions\FieldMask;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\ScopedQuery;
use App\Domain\Permissions\StepUp;
use App\Domain\Saas\FeatureFlags;
use App\Domain\Saas\SaasPlan;
use App\Domain\Saas\SaasSubscription;
use App\Domain\Saas\SubscriptionService;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

function piUser(Tenant $t, string $email, string $role, array $scopes): TenantUser
{
    return app(TenantContext::class)->run($t->toCurrent(), function () use ($email, $role, $scopes): TenantUser {
        $db = DB::connection('tenant');
        $id = $db->table('users')->insertGetId(['name' => $email, 'email' => $email, 'password' => Hash::make('x-long-password-1')]);
        $roleId = $db->table('roles')->where('code', $role)->value('id');
        $db->table('user_roles')->insert(['user_id' => $id, 'role_id' => $roleId]);
        foreach ($scopes as [$type, $sid]) {
            $db->table('user_scopes')->insert(['user_id' => $id, 'role_id' => $roleId, 'scope_type' => $type, 'scope_id' => $sid]);
        }

        return TenantUser::query()->findOrFail($id);
    });
}

beforeEach(function () {
    config(['cache.default' => 'database']);
    app()->instance(ClockInterface::class, new MockClock('2026-12-06 08:00:00 UTC'));
    $this->t = app(TenantRegistrar::class)->register('PI-A', 'pi-a', new ProvisioningInput('Boss', 'boss@pi-a.test', Hash::make('correct-horse-battery')))->refresh();
    $this->owner = app(TenantContext::class)->run($this->t->toCurrent(), fn () => TenantUser::query()->firstOrFail());
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    SaasSubscription::query()->where('tenant_id', $this->t->id)->delete();
    if (isset($this->plan)) {
        $this->plan->delete();
    }
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('answers Gate checks with the permission codes', function () {
    $support = piUser($this->t, 's@pi-a.test', 'support', [['all', 0]]);
    app(TenantContext::class)->run($this->t->toCurrent(), function () use ($support) {
        expect(Gate::forUser($this->owner)->allows('users.manage'))->toBeTrue()
            ->and(Gate::forUser($support)->allows('users.manage'))->toBeFalse()
            ->and(Gate::forUser($support)->denies('roles.manage'))->toBeTrue();
    });
});

it('limits a list to the user\'s scopes and returns nothing without one', function () {
    $mgr = piUser($this->t, 'm@pi-a.test', 'manager', [['branch', 7]]);
    $none = piUser($this->t, 'n@pi-a.test', 'manager', []);
    $tech = piUser($this->t, 'tech@pi-a.test', 'technician', [['assigned', 0], ['zone', 3]]);

    app(TenantContext::class)->run($this->t->toCurrent(), function () use ($mgr, $none, $tech) {
        $db = DB::connection('tenant');
        $db->statement('CREATE TEMPORARY TABLE scoped_rows (id INT PRIMARY KEY, branch_id INT NULL, zone_id INT NULL, assigned_to INT NULL, created_by INT NULL)');
        $db->table('scoped_rows')->insert([
            ['id' => 1, 'branch_id' => 7, 'zone_id' => 1, 'assigned_to' => null, 'created_by' => null],
            ['id' => 2, 'branch_id' => 8, 'zone_id' => 3, 'assigned_to' => null, 'created_by' => null],
            ['id' => 3, 'branch_id' => 8, 'zone_id' => 9, 'assigned_to' => $tech->id, 'created_by' => null],
            ['id' => 4, 'branch_id' => 8, 'zone_id' => 9, 'assigned_to' => null, 'created_by' => null],
        ]);
        $ids = fn (int $userId, string $perm) => app(ScopedQuery::class)->apply($db->table('scoped_rows'), $userId, $perm)->orderBy('id')->pluck('id')->all();

        expect($ids($this->owner->id, 'users.manage'))->toBe([1, 2, 3, 4])      // "all"
            ->and($ids($mgr->id, 'users.manage'))->toBe([1])                    // own branch only
            ->and($ids($none->id, 'users.manage'))->toBe([])                    // no scope, no rows
            ->and($ids($tech->id, 'tickets.view'))->toBe([2, 3]);               // zone 3 or assigned to them
    });
});

it('masks protected values and logs every reveal with a reason', function () {
    expect(FieldMask::phone('01712345678'))->toBe('017*****678')
        ->and(FieldMask::nid('1234567890123'))->toBe('**********123')
        ->and(FieldMask::email('rahim@example.com'))->toBe('r****@example.com');

    $support = piUser($this->t, 's2@pi-a.test', 'support', [['all', 0]]);
    app(TenantContext::class)->run($this->t->toCurrent(), function () use ($support) {
        $mask = app(FieldMask::class);
        app(StepUp::class)->grant($this->owner->id);
        expect(fn () => $mask->reveal($this->owner->id, 'customers.secret.reveal', 'customer', 5, 'pppoe_password', 'secret', ''))->toThrow(PermissionException::class);
        expect($mask->reveal($this->owner->id, 'customers.secret.reveal', 'customer', 5, 'pppoe_password', 'secret', 'customer asked on phone', '10.0.0.1'))->toBe('secret');

        $log = DB::connection('tenant')->table('data_access_logs')->get();
        expect($log)->toHaveCount(1)->and($log[0]->field)->toBe('pppoe_password')->and($log[0]->reason)->toBe('customer asked on phone');

        expect(fn () => $mask->reveal($support->id, 'users.manage', 'customer', 5, 'nid', '123', 'why not'))->toThrow(AccessDenied::class);
        expect(DB::connection('tenant')->table('data_access_logs')->count())->toBe(1); // a refused reveal is not a reveal
    });
});

it('hides a module the plan does not include', function () {
    $this->plan = SaasPlan::query()->create(['code' => 'pi-'.uniqid(), 'name' => 'Lite', 'features' => ['billing']]);
    app(SubscriptionService::class)->start($this->t, $this->plan);
    Route::middleware(['web', 'tenant', 'auth', 'feature:sms'])->get('/_probe/sms', fn () => 'sms page');
    Route::middleware(['web', 'tenant', 'auth', 'feature:billing'])->get('/_probe/billing', fn () => 'billing page');

    $as = fn () => $this->actingAs($this->owner)->withSession([EnsureSessionIsValid::SESSION_TENANT => $this->t->uuid]);
    $as()->get('http://pi-a.isp.test/_probe/billing')->assertOk();
    $as()->get('http://pi-a.isp.test/_probe/sms')->assertNotFound();
    app(TenantContext::class)->run($this->t->toCurrent(), fn () => expect(app(FeatureFlags::class)->enabled('sms'))->toBeFalse());
});

it('shows only the sidebar entries the user may use', function () {
    $support = piUser($this->t, 's3@pi-a.test', 'support', [['all', 0]]);
    $page = fn (TenantUser $u) => $this->actingAs($u)->withSession([EnsureSessionIsValid::SESSION_TENANT => $this->t->uuid])->get('http://pi-a.isp.test/dashboard');
    $page($this->owner)->assertInertia(fn ($p) => $p->where('permissions', fn ($list) => in_array('users.manage', $list->all(), true)));
    $this->flushSession(); // a new person signs in: the session of the first one must not carry over
    $page($support)->assertInertia(fn ($p) => $p->where('permissions', fn ($list) => ! in_array('users.manage', $list->all(), true)));
});
