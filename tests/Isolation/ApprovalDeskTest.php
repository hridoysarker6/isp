<?php

declare(strict_types=1);

use App\Domain\Auth\Http\EnsureSessionIsValid;
use App\Domain\Auth\TenantUser;
use App\Domain\Payments\MoneyAccounts;
use App\Domain\Payments\PaymentService;
use App\Domain\Permissions\StepUp;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

function adIn(Tenant $t, Closure $fn): mixed
{
    return app(TenantContext::class)->run($t->toCurrent(), $fn);
}

function adStaff(Tenant $t, string $role, string $email): TenantUser
{
    return adIn($t, function () use ($role, $email) {
        $db = DB::connection('tenant');
        $id = $db->table('users')->insertGetId(['name' => ucfirst($role), 'email' => $email, 'password' => Hash::make('x-long-password-1')]);
        $roleId = $db->table('roles')->where('code', $role)->value('id');
        $db->table('user_roles')->insert(['user_id' => $id, 'role_id' => $roleId]);
        $db->table('user_scopes')->insert(['user_id' => $id, 'role_id' => $roleId, 'scope_type' => 'all', 'scope_id' => 0]);

        return TenantUser::query()->findOrFail($id);
    });
}

beforeEach(function () {
    config(['cache.default' => 'database']);
    app()->instance(ClockInterface::class, new MockClock('2026-12-06 08:00:00 UTC'));
    $this->t = app(TenantRegistrar::class)->register('AD', 'ad-a', new ProvisioningInput('Boss', 'boss@ad-a.test', Hash::make('correct-horse-battery')))->refresh();
    $this->owner = adIn($this->t, fn () => TenantUser::query()->where('email', 'boss@ad-a.test')->firstOrFail());
    $this->support = adStaff($this->t, 'support', 'support@ad-a.test');
    $this->operator = adStaff($this->t, 'operator', 'operator@ad-a.test');
    $this->session = [EnsureSessionIsValid::SESSION_TENANT => $this->t->uuid];
    // each person starts with their own session, as they would in their own browser
    $this->as = fn (TenantUser $u) => tap($this, fn () => $this->flushSession())->actingAs($u)->withSession($this->session);
    $this->url = fn (string $p) => 'http://ad-a.isp.test/'.$p;

    $this->conn = adIn($this->t, function () {
        $db = DB::connection('tenant');
        $customer = $db->table('customers')->insertGetId(['uuid' => (string) str()->uuid(), 'code' => 'C000001', 'name' => 'Rahim', 'phone' => '01711111111', 'status' => 'active']);
        $package = $db->table('packages')->insertGetId(['code' => 'P1', 'name' => 'Home 5', 'speed_down_kbps' => 5000, 'speed_up_kbps' => 5000, 'price_minor' => 50000]);

        return $db->table('connections')->insertGetId(['uuid' => (string) str()->uuid(), 'customer_id' => $customer, 'package_id' => $package,
            'pppoe_username' => 'rahim1', 'billing_type' => 'postpaid', 'billing_cycle' => 'calendar', 'status' => 'active']);
    });
    // 6 December + 5 days: more than the support role's 3 day limit
    $this->ask = fn (string $until = '2026-12-11') => ($this->as)($this->support)->post(($this->url)("admin/connections/{$this->conn}/promise"), ['until' => $until, 'note' => 'Salary on the 10th']);
    $this->request = fn () => adIn($this->t, fn () => DB::connection('tenant')->table('approval_requests')->orderByDesc('created_at')->orderByDesc('id')->first());
    $this->promises = fn () => adIn($this->t, fn () => DB::connection('tenant')->table('promises')->count());
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('sends an over-limit promise for approval and carries it out when someone with the right approves', function () {
    ($this->ask)()->assertSessionHasNoErrors();
    expect(($this->promises)())->toBe(0)->and(($this->request)()->status)->toBe('pending');
    ($this->ask)()->assertSessionHasErrors('user'); // already waiting

    $id = ($this->request)()->id;
    ($this->as)($this->support)->get(($this->url)('admin/approvals'))->assertInertia(fn ($p) => $p->component('admin/Approvals')->where('waiting.0.mine', true)->where('waiting.0.can_decide', false)->where('waiting.0.days', 5));
    ($this->as)($this->operator)->get(($this->url)('admin/approvals'))->assertInertia(fn ($p) => $p->has('waiting', 0));
    ($this->as)($this->operator)->post(($this->url)("admin/approvals/{$id}/approve"), ['note' => 'ok'])->assertSessionHasErrors('user');
    ($this->as)($this->operator)->post(($this->url)("admin/approvals/{$id}/reject"), ['note' => 'no'])->assertSessionHasErrors('user');
    ($this->as)($this->support)->post(($this->url)("admin/approvals/{$id}/approve"), ['note' => 'mine'])->assertSessionHasErrors('user');

    ($this->as)($this->owner)->post(($this->url)("admin/approvals/{$id}/approve"), [])->assertSessionHasErrors('note');
    ($this->as)($this->owner)->post(($this->url)("admin/approvals/{$id}/approve"), ['note' => 'Known customer'])->assertSessionHasNoErrors();
    expect(($this->promises)())->toBe(1)->and(($this->request)()->status)->toBe('executed');
    ($this->as)($this->support)->get(($this->url)('admin/approvals'))->assertInertia(fn ($p) => $p->has('waiting', 0)->where('history.0.status', 'executed')->where('history.0.decided_by', 'Boss'));
});

it('does a promise within the limit at once, and lets a request be refused or taken back', function () {
    ($this->ask)('2026-12-12')->assertSessionHasNoErrors();
    $id = ($this->request)()->id;
    ($this->as)($this->owner)->post(($this->url)("admin/approvals/{$id}/cancel"))->assertSessionHasErrors('user'); // not theirs
    ($this->as)($this->support)->post(($this->url)("admin/approvals/{$id}/cancel"))->assertSessionHasNoErrors();
    expect(($this->request)()->status)->toBe('cancelled');

    ($this->ask)()->assertSessionHasNoErrors();
    $second = adIn($this->t, fn () => DB::connection('tenant')->table('approval_requests')->where('status', 'pending')->value('id'));
    ($this->as)($this->owner)->post(($this->url)("admin/approvals/{$second}/reject"), ['note' => 'Too long'])->assertSessionHasNoErrors();
    expect(($this->promises)())->toBe(0);

    ($this->ask)('2026-12-08')->assertSessionHasNoErrors(); // 2 days, within the limit
    expect(($this->promises)())->toBe(1);
});

it('keeps a request pending when it can no longer be carried out', function () {
    ($this->ask)()->assertSessionHasNoErrors();
    $id = ($this->request)()->id;
    // meanwhile the owner gave a promise themself
    ($this->as)($this->owner)->post(($this->url)("admin/connections/{$this->conn}/promise"), ['until' => '2026-12-09'])->assertSessionHasNoErrors();

    ($this->as)($this->owner)->post(($this->url)("admin/approvals/{$id}/approve"), ['note' => 'ok'])->assertSessionHasErrors('user');
    expect(($this->request)()->status)->toBe('pending')->and(($this->promises)())->toBe(1)
        ->and(adIn($this->t, fn () => DB::connection('tenant')->table('approval_decisions')->count()))->toBe(0);
});

it('lets the owner change a role limit, which then decides what needs approval', function () {
    $limit = fn (array $d) => ($this->as)($this->owner)->put(($this->url)('admin/roles/support/limit'), $d);
    $limit(['key' => 'promise_days', 'value' => 7])->assertSessionHasErrors('step_up');
    adIn($this->t, fn () => app(StepUp::class)->grant($this->owner->id));
    $limit(['key' => 'nonsense', 'value' => 7])->assertSessionHasErrors('key');
    $limit(['key' => 'promise_days', 'value' => 7])->assertSessionHasNoErrors();

    ($this->as)($this->owner)->get(($this->url)('admin/roles?role=support'))->assertInertia(fn ($p) => $p->where('role.limits', fn ($l) => collect($l)->firstWhere('key', 'promise_days')['value'] === 7));
    ($this->ask)()->assertSessionHasNoErrors();
    expect(($this->promises)())->toBe(1)->and(($this->request)())->toBeNull();
});

it('sends a big refund for approval, asks the approver for their password, then pays it back once', function () {
    $accountant = adStaff($this->t, 'accountant', 'acc@ad-a.test');
    [$payment, $account] = adIn($this->t, function () {
        $account = app(MoneyAccounts::class)->create($this->owner->id, 'CASH1', 'Counter', 'cash_drawer', null);
        $customer = (int) DB::connection('tenant')->table('customers')->value('id');
        $paid = app(PaymentService::class)->receive(null, $customer, 500_000, 'cash', 'counter', $account, 'ad-1');

        return [$paid['payment_id'], $account];
    });
    $refunds = fn () => adIn($this->t, fn () => DB::connection('tenant')->table('refunds')->count());
    $ask = fn (string $taka) => ($this->as)($accountant)->post(($this->url)("admin/payments/{$payment}/refund"), ['amount' => $taka, 'reason' => 'Paid twice', 'money_account_id' => $account]);

    $ask('9000')->assertSessionHasErrors('user'); // more than was paid: never reaches an approver
    expect(($this->request)())->toBeNull();

    $ask('3000')->assertSessionHasNoErrors(); // above the accountant's 2000 taka
    expect($refunds())->toBe(0)->and((int) ($this->request)()->amount_minor)->toBe(300_000);
    $id = ($this->request)()->id;

    $approve = fn () => ($this->as)($this->owner)->post(($this->url)("admin/approvals/{$id}/approve"), ['note' => 'Checked the receipt']);
    $approve()->assertSessionHasErrors('step_up');
    expect($refunds())->toBe(0);

    adIn($this->t, fn () => app(StepUp::class)->grant($this->owner->id));
    $approve()->assertSessionHasNoErrors();
    $approve()->assertSessionHasErrors('user'); // already done
    expect($refunds())->toBe(1)->and(($this->request)()->status)->toBe('executed')
        ->and(adIn($this->t, fn () => (int) DB::connection('tenant')->table('refunds')->value('approved_by')))->toBe($this->owner->id);
});
