<?php

declare(strict_types=1);

use App\Domain\Permissions\AccessDenied;
use App\Domain\Permissions\ApprovalService;
use App\Domain\Permissions\Authorizer;
use App\Domain\Permissions\Grade;
use App\Domain\Permissions\Outcome;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\PermissionMatrix;
use App\Domain\Permissions\PermissionResolver;
use App\Domain\Permissions\PermissionSync;
use App\Domain\Permissions\RoleAdministration;
use App\Domain\Permissions\StepUp;
use App\Domain\Permissions\Subject;
use App\Domain\Settings\SettingsResolver;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

beforeEach(function () {
    config(['cache.default' => 'database']);
    $this->clock = new MockClock('2026-12-05 08:00:00 UTC');
    app()->instance(ClockInterface::class, $this->clock);
    foreach ([SettingsResolver::class, StepUp::class, PermissionResolver::class, Authorizer::class, ApprovalService::class, RoleAdministration::class, PermissionSync::class] as $c) {
        app()->forgetInstance($c);
    }

    $this->tenant = app(TenantRegistrar::class)->register('Perm Co', 'perm-co', new ProvisioningInput('Boss', 'boss@example.test', Hash::make('x-secret-123')))->refresh();
    app(TenantContext::class)->switchTo($this->tenant->toCurrent());
    $this->resolver = app(PermissionResolver::class);
    $this->stepUp = app(StepUp::class);
    $this->approvals = app(ApprovalService::class);
    $this->admin = app(RoleAdministration::class);
    $this->owner = (int) DB::connection('tenant')->table('users')->where('email', 'boss@example.test')->value('id');
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->tenant->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->tenant->db_user}'@'%'");
});

/** Creates a user holding $role with the given scopes (default: all). */
function staff(string $role, array $scopes = [['all', 0]]): int
{
    static $n = 0;
    $n++;
    $db = DB::connection('tenant');
    $id = (int) $db->table('users')->insertGetId(['name' => $role.$n, 'email' => $role.$n.'@example.test', 'password' => 'x']);
    $roleId = (int) $db->table('roles')->where('code', $role)->value('id');
    $db->table('user_roles')->insert(['user_id' => $id, 'role_id' => $roleId]);
    foreach ($scopes as [$type, $sid]) {
        $db->table('user_scopes')->insert(['user_id' => $id, 'role_id' => $roleId, 'scope_type' => $type, 'scope_id' => $sid]);
    }
    app(PermissionResolver::class)->forgetUser($id);

    return $id;
}

it('reflects every cell of the matrix for every role', function () {
    $users = [];
    foreach (PermissionMatrix::ROLES as $role) {
        $users[$role] = staff($role);
        $this->stepUp->grant($users[$role]);
    }

    $checked = 0;
    foreach (PermissionMatrix::permissions() as $permission) {
        $grades = PermissionMatrix::grades($permission);
        foreach (PermissionMatrix::ROLES as $role) {
            $grade = $grades[$role] ?? null;
            $plain = $this->resolver->check($users[$role], $permission);
            $read = $this->resolver->check($users[$role], $permission, readOnly: true);
            match (true) {
                $grade === null => expect([$plain->outcome, $read->outcome])->toBe([Outcome::Deny, Outcome::Deny], "$role $permission"),
                $grade === Grade::View => expect([$plain->allowed(), $read->allowed()])->toBe([PermissionMatrix::isRead($permission), true], "$role $permission"),
                default => expect([$plain->allowed(), $read->allowed()])->toBe([true, true], "$role $permission"),
            };
            $checked++;
        }
    }
    expect($checked)->toBe(count(PermissionMatrix::permissions()) * count(PermissionMatrix::ROLES));
});

it('denies by default and rejects unknown permission codes', function () {
    $nobody = (int) DB::connection('tenant')->table('users')->insertGetId(['name' => 'N', 'email' => 'n@example.test', 'password' => 'x']);
    expect($this->resolver->check($nobody, 'customers.view')->outcome)->toBe(Outcome::Deny);
    $this->resolver->check($this->owner, 'customers.vieww');
})->throws(PermissionException::class);

it('seeds the first admin as owner with all scope', function () {
    expect($this->resolver->roleCodes($this->owner))->toBe(['owner']);
    expect($this->resolver->check($this->owner, 'customers.view', new Subject(branchId: 99))->allowed())->toBeTrue();
});

it('checks scope against the record, per role', function () {
    $mgr = staff('manager', [['branch', 5]]);
    expect($this->resolver->check($mgr, 'customers.edit', new Subject(branchId: 5))->allowed())->toBeTrue()
        ->and($this->resolver->check($mgr, 'customers.edit', new Subject(branchId: 6))->reason)->toBe('out_of_scope')
        ->and($this->resolver->check($mgr, 'customers.edit')->allowed())->toBeTrue(); // route-level, no record

    $op = staff('operator', [['own', 0]]);
    expect($this->resolver->check($op, 'customers.edit', new Subject(createdBy: $op))->allowed())->toBeTrue()
        ->and($this->resolver->check($op, 'customers.edit', new Subject(createdBy: $mgr))->allowed())->toBeFalse();

    $col = staff('collector', [['assigned', 0]]);
    expect($this->resolver->check($col, 'customers.view', new Subject(assignedTo: $col))->allowed())->toBeTrue()
        ->and($this->resolver->check($col, 'customers.view', new Subject(assignedTo: $op))->allowed())->toBeFalse();

    $reseller = staff('support', [['reseller', 7]]);
    expect($this->resolver->check($reseller, 'customers.view', new Subject(resellerPath: [9, 7, 1]))->allowed())->toBeTrue()
        ->and($this->resolver->check($reseller, 'customers.view', new Subject(resellerPath: [9, 8]))->allowed())->toBeFalse();
});

it('treats a role with no scope rows as having no record access', function () {
    $u = staff('manager', []);
    expect($this->resolver->check($u, 'customers.edit', new Subject(branchId: 1))->reason)->toBe('out_of_scope');
});

it('applies role limits at the exact boundary', function () {
    $acc = staff('accountant');
    expect($this->resolver->check($acc, 'discounts.apply', amount: 5)->allowed())->toBeTrue()
        ->and($this->resolver->check($acc, 'discounts.apply', amount: 6)->outcome)->toBe(Outcome::NeedsApproval);

    $this->stepUp->grant($acc);
    expect($this->resolver->check($acc, 'payments.refund', amount: 200_000)->allowed())->toBeTrue()
        ->and($this->resolver->check($acc, 'payments.refund', amount: 200_001)->outcome)->toBe(Outcome::NeedsApproval);

    $support = staff('support');
    expect($this->resolver->check($support, 'service.promise', amount: 3)->allowed())->toBeTrue()
        ->and($this->resolver->check($support, 'service.promise', amount: 4)->outcome)->toBe(Outcome::NeedsApproval);

    // full grade ignores limits
    $this->stepUp->grant($this->owner);
    expect($this->resolver->check($this->owner, 'payments.refund', amount: 99_999_999)->allowed())->toBeTrue();
});

it('asks for step-up and forgets it after the window', function () {
    expect($this->resolver->check($this->owner, 'payments.refund')->outcome)->toBe(Outcome::NeedsStepUp);
    $this->stepUp->grant($this->owner);
    expect($this->resolver->check($this->owner, 'payments.refund')->allowed())->toBeTrue();
    $this->clock->sleep(299);
    expect($this->resolver->check($this->owner, 'payments.refund')->allowed())->toBeTrue();
    $this->clock->sleep(2);
    expect($this->resolver->check($this->owner, 'payments.refund')->outcome)->toBe(Outcome::NeedsStepUp);
});

it('audits denials made through the authorizer', function () {
    $sp = staff('support');
    expect(fn () => app(Authorizer::class)->ensure($sp, 'payments.refund'))->toThrow(AccessDenied::class);
    $row = DB::connection('tenant')->table('audit_logs')->where('user_id', $sp)->first();
    expect($row->action)->toBe('payments.refund')->and($row->result)->toBe('denied');
});

it('runs maker-checker: approve, consume once, and only for the frozen payload', function () {
    $acc = staff('accountant');
    $payload = ['payment_id' => 42, 'amount_minor' => 500_000];
    $id = $this->approvals->request($acc, 'refund', 'payments.refund', $payload, 500_000);

    // a different payload does not match
    $this->stepUp->grant($this->owner);
    $this->approvals->approve($this->owner, $id, 'checked with customer');
    expect(fn () => $this->approvals->consume($id, ['payment_id' => 42, 'amount_minor' => 600_000]))->toThrow(PermissionException::class);

    // key order does not matter
    $this->approvals->consume($id, ['amount_minor' => 500_000, 'payment_id' => 42]);
    expect(fn () => $this->approvals->consume($id, $payload))->toThrow(PermissionException::class, 'executed');
    expect(DB::connection('tenant')->table('approval_requests')->where('id', $id)->value('status'))->toBe('executed');
});

it('refuses requester = approver when someone else could approve', function () {
    $acc = staff('accountant');
    $this->stepUp->grant($acc);
    $id = $this->approvals->request($acc, 'refund', 'payments.refund', ['x' => 1], 100_000);
    expect(fn () => $this->approvals->approve($acc, $id, 'self'))->toThrow(PermissionException::class);
});

it('refuses an approver whose own limit is too small, and rejections are final', function () {
    $mgr = staff('manager');
    $acc = staff('accountant');
    $id = $this->approvals->request($acc, 'refund', 'payments.refund', ['x' => 1], 500_000);
    $this->stepUp->grant($mgr);
    expect(fn () => $this->approvals->approve($mgr, $id, 'ok'))->toThrow(PermissionException::class, 'not eligible');

    $this->approvals->reject($mgr, $id, 'too big');
    $this->stepUp->grant($this->owner);
    expect(fn () => $this->approvals->approve($this->owner, $id, 'ok'))->toThrow(PermissionException::class, 'rejected');
});

it('lets a sole owner self-approve only with step-up, reason and no other eligible approver', function () {
    $this->stepUp->grant($this->owner);
    $id = $this->approvals->request($this->owner, 'refund', 'payments.refund', ['x' => 1], 100_000);
    $this->approvals->approve($this->owner, $id, 'my own decision');
    expect(DB::connection('tenant')->table('approval_decisions')->where('approval_id', $id)->value('self_approved'))->toBe(1);
    $this->approvals->consume($id, ['x' => 1]);

    // without step-up
    $this->stepUp->revoke($this->owner);
    $id2 = $this->approvals->request($this->owner, 'refund', 'payments.refund', ['x' => 2], 100_000);
    expect(fn () => $this->approvals->approve($this->owner, $id2, 'r'))->toThrow(PermissionException::class, 'step-up');

    // an eligible second approver switches the exemption off
    $mgr = staff('manager');
    $this->stepUp->grant($this->owner);
    $this->stepUp->grant($mgr);
    expect(fn () => $this->approvals->approve($this->owner, $id2, 'r'))->toThrow(PermissionException::class, 'Another eligible approver');
    $this->approvals->approve($mgr, $id2, 'looks fine');
});

it('needs two distinct approvers for dual-approval actions', function () {
    $nw = staff('network');
    $mgr = staff('manager');
    $id = $this->approvals->request($nw, 'abuse_hold', 'service.hold.abuse_legal', ['connection' => 1]);
    $this->approvals->approve($this->owner, $id, 'legal letter');
    expect(DB::connection('tenant')->table('approval_requests')->where('id', $id)->value('status'))->toBe('pending');
    expect(fn () => $this->approvals->approve($this->owner, $id, 'again'))->toThrow(PermissionException::class);
    $this->approvals->approve($mgr, $id, 'confirmed');
    expect(DB::connection('tenant')->table('approval_requests')->where('id', $id)->value('status'))->toBe('approved');

    $own = $this->approvals->request($this->owner, 'abuse_hold', 'service.hold.abuse_legal', ['connection' => 2]);
    $this->stepUp->grant($this->owner);
    expect(fn () => $this->approvals->approve($this->owner, $own, 'self'))->toThrow(PermissionException::class, 'Dual');
});

it('expires approval requests', function () {
    $acc = staff('accountant');
    $id = $this->approvals->request($acc, 'refund', 'payments.refund', ['x' => 1], 100_000);
    $this->stepUp->grant($this->owner);
    $this->approvals->approve($this->owner, $id, 'fine');
    $this->clock->sleep(25 * 3600);
    expect(fn () => $this->approvals->consume($id, ['x' => 1]))->toThrow(PermissionException::class, 'expired');
    expect($this->approvals->expireOverdue())->toBe(1);
});

it('keeps separation of duties when managing roles', function () {
    $this->stepUp->grant($this->owner);
    $u = staff('support');
    $stranger = (int) DB::connection('tenant')->table('users')->insertGetId(['name' => 'S', 'email' => 's@example.test', 'password' => 'x']);

    // nobody grants themselves
    expect(fn () => $this->admin->assignRole($this->owner, $this->owner, 'owner', [['type' => 'all']]))->toThrow(PermissionException::class, 'themselves');

    // a manager manages only lower roles
    $mgr = staff('manager');
    $this->stepUp->grant($mgr);
    expect(fn () => $this->admin->assignRole($mgr, $stranger, 'manager', [['type' => 'all']]))->toThrow(PermissionException::class, 'below your own');
    $this->admin->assignRole($mgr, $stranger, 'operator', [['type' => 'branch', 'id' => 3]]);
    expect($this->resolver->check($stranger, 'customers.view', new Subject(branchId: 3))->allowed())->toBeTrue();

    // a role needs a scope
    expect(fn () => $this->admin->assignRole($this->owner, $u, 'technician', []))->toThrow(PermissionException::class, 'scope');

    // revoke takes effect immediately (cache invalidated)
    $this->admin->revokeRole($mgr, $stranger, 'operator');
    expect($this->resolver->check($stranger, 'customers.view')->outcome)->toBe(Outcome::Deny);

    // an unprivileged user cannot manage anyone
    expect(fn () => $this->admin->assignRole($u, $stranger, 'technician', [['type' => 'all']]))->toThrow(AccessDenied::class);
});

it('never lets the last owner go', function () {
    $this->stepUp->grant($this->owner);
    expect(fn () => $this->admin->revokeRole($this->owner, $this->owner, 'owner'))->toThrow(PermissionException::class, 'last owner');

    $second = staff('support');
    $this->admin->assignRole($this->owner, $second, 'owner', [['type' => 'all']]);
    $this->admin->revokeRole($this->owner, $second, 'owner');
    expect($this->resolver->roleCodes($second))->toBe(['support']);
});

it('keeps system roles as templates and stops privilege escalation through custom roles', function () {
    $this->stepUp->grant($this->owner);
    expect(fn () => $this->admin->grantPermission($this->owner, 'manager', 'gateways.configure', Grade::Full))->toThrow(PermissionException::class, 'clone');

    $this->admin->cloneRole($this->owner, 'support', 'night_support', 'Night support');
    $this->admin->grantPermission($this->owner, 'night_support', 'invoices.adjust', Grade::Limited);
    $u = staff('night_support');
    expect($this->resolver->check($u, 'invoices.adjust')->allowed())->toBeTrue()
        ->and(DB::connection('tenant')->table('roles')->where('code', 'night_support')->value('parent_template'))->toBe('support');

    // a manager (roles.manage not held) cannot even try; an owner-level holder of a role cannot raise it
    $mgr = staff('manager');
    $this->stepUp->grant($mgr);
    expect(fn () => $this->admin->cloneRole($mgr, 'support', 'x', 'X'))->toThrow(AccessDenied::class);

    // limits of a custom role are editable by someone who does not hold it
    $this->admin->setLimit($this->owner, 'night_support', 'promise_days', 5);
    expect($this->resolver->check($u, 'service.promise', amount: 5)->allowed())->toBeTrue();
});

it('does not let a user raise a limit of their own role', function () {
    $this->stepUp->grant($this->owner);
    $this->admin->cloneRole($this->owner, 'manager', 'branch_mgr', 'Branch manager');
    $this->admin->grantPermission($this->owner, 'branch_mgr', 'roles.manage', Grade::Limited);
    $bm = staff('branch_mgr');
    $this->stepUp->grant($bm);
    expect(fn () => $this->admin->setLimit($bm, 'branch_mgr', 'refund_minor', 999_999_999))->toThrow(PermissionException::class, 'yourself');
    $this->admin->setLimit($bm, 'branch_mgr', 'refund_minor', 10); // lowering is fine
});

it('syncs new permissions to system roles only and is idempotent', function () {
    $this->stepUp->grant($this->owner);
    $this->admin->cloneRole($this->owner, 'accountant', 'acc2', 'Acc 2');
    $before = DB::connection('tenant')->table('role_permissions')->count();
    $custom = DB::connection('tenant')->table('role_permissions')->where('role_id', DB::connection('tenant')->table('roles')->where('code', 'acc2')->value('id'))->count();

    DB::connection('tenant')->table('role_permissions')->where('role_id', DB::connection('tenant')->table('roles')->where('code', 'owner')->value('id'))->where('permission', 'targets.set')->delete();
    app(PermissionSync::class)->sync();
    app(PermissionSync::class)->sync();

    expect(DB::connection('tenant')->table('role_permissions')->count())->toBe($before)
        ->and(DB::connection('tenant')->table('role_permissions')->where('role_id', DB::connection('tenant')->table('roles')->where('code', 'acc2')->value('id'))->count())->toBe($custom);
});

it('records role changes in an audit log that cannot be edited', function () {
    $this->stepUp->grant($this->owner);
    $this->admin->assignRole($this->owner, staff('support'), 'technician', [['type' => 'all']]);
    $row = DB::connection('tenant')->table('audit_logs')->where('action', 'role.assigned')->first();
    expect($row)->not->toBeNull()->and($row->user_id)->toBe($this->owner)->and($row->result)->toBe('allowed');

    $triggers = DB::connection('tenant')->select("SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = 'audit_logs'");
    if ($triggers === []) {
        $this->markTestSkipped('Triggers not available on this MySQL account.');
    }
    expect(fn () => DB::connection('tenant')->table('audit_logs')->update(['action' => 'x']))->toThrow(QueryException::class);
});
