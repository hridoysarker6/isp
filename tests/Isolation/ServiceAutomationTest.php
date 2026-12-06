<?php

declare(strict_types=1);

use App\Domain\Auth\TenantUser;
use App\Domain\Billing\InvoiceService;
use App\Domain\Core\Customers;
use App\Domain\Core\Packages;
use App\Domain\Network\Drivers\FakeDriver;
use App\Domain\Network\NetworkCommands;
use App\Domain\Network\NetworkDriver;
use App\Domain\Network\Routers;
use App\Domain\Payments\MoneyAccounts;
use App\Domain\Payments\PaymentService;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\StepUp;
use App\Domain\Service\ConnectionStateService;
use App\Domain\Service\PackageChanges;
use App\Domain\Service\PayLinks;
use App\Domain\Service\Reactivation;
use App\Domain\Service\ServiceActions;
use App\Domain\Service\SuspensionSweep;
use App\Domain\Service\Tickets;
use App\Domain\Settings\ScopeType as S;
use App\Domain\Settings\SettingsService;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

function svIn(Tenant $t, Closure $fn): mixed
{
    return app(TenantContext::class)->run($t->toCurrent(), $fn);
}

/** An active invoice-billed customer on the router, with this month's invoice already issued. @return array{customer: int, conn: int} */
function svCustomer(int $owner, int $pkg, int $router, string $user, string $phone = '01712345678'): array
{
    $c = app(Customers::class);
    $made = $c->create($owner, ['name' => 'Cust '.$user, 'phone' => $phone]);
    $conn = $c->addConnection($owner, $made['id'], $pkg, $user);
    DB::connection('tenant')->table('connections')->where('id', $conn['id'])->update([
        'status' => 'active', 'billing_type' => 'prepaid_invoice', 'billing_cycle' => 'calendar_month', 'billing_day' => 1, 'activated_at' => '2026-12-01 08:00:00', 'router_id' => $router,
    ]);
    app(InvoiceService::class)->generateFor($conn['id']);

    return ['customer' => $made['id'], 'conn' => $conn['id']];
}

function svConn(int $id): stdClass
{
    return DB::connection('tenant')->table('connections')->where('id', $id)->first();
}

/** @return list<string> */
function svCommands(int $connId, string $status = 'pending'): array
{
    return DB::connection('tenant')->table('network_commands')->where('connection_id', $connId)->where('status', $status)->orderBy('id')->pluck('command')->all();
}

function svActiveHolds(int $connId): array
{
    return DB::connection('tenant')->table('connection_holds')->where('connection_id', $connId)->whereNull('cleared_at')->orderBy('id')->pluck('level', 'reason_code')->all();
}

beforeEach(function () {
    config(['cache.default' => 'database']);
    $this->clock = new MockClock('2026-12-07 04:00:00 UTC'); // 10:00 in Dhaka
    app()->instance(ClockInterface::class, $this->clock);
    $this->fake = new FakeDriver;
    app()->instance(NetworkDriver::class, $this->fake);
    $this->t = app(TenantRegistrar::class)->register('SV', 'sv-a', new ProvisioningInput('Boss', 'boss@sv-a.test', Hash::make('correct-horse-battery')))->refresh();
    $this->owner = svIn($this->t, fn () => (int) TenantUser::query()->where('email', 'boss@sv-a.test')->value('id'));
    svIn($this->t, function () {
        app(StepUp::class)->grant($this->owner);
        $this->pkg = app(Packages::class)->create($this->owner, 'HOME5', 'Home 5', 'pppoe', 5_000, 5_000, 50_000);
        $this->pkg2 = app(Packages::class)->create($this->owner, 'HOME10', 'Home 10', 'pppoe', 10_000, 10_000, 80_000);
        $this->bkash = app(MoneyAccounts::class)->create($this->owner, 'BK1', 'bKash 01711111111', 'bkash', '01711111111');
        $routers = app(Routers::class);
        $this->router = $routers->create($this->owner, ['name' => 'core-1', 'host' => '10.99.0.2', 'api_user' => 'isp-api', 'api_password' => 's3cret-pass']);
        $routers->setMode($this->owner, $this->router, 'normal');
        $routers->testConnection($this->owner, $this->router);
        $routers->setWriteOwner($this->owner, $this->router, 'new');
        // most tests are about the ladder, not about whether a warning text went out; one test turns it back on
        app(SettingsService::class)->set('suspend.require_warning_sent', S::Tenant, 0, false);
    });
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('limits an overdue line on the first day past grace, once, and the router follows', function () {
    svIn($this->t, function () {
        $x = svCustomer($this->owner, $this->pkg, $this->router, 'rafi01');
        $sweep = app(SuspensionSweep::class);

        $this->clock->modify('2026-12-13 04:00:00 UTC'); // due 11th + 2 days grace: still served
        expect($sweep->run('due')['executed'])->toBe(0)->and(svConn($x['conn'])->service_level)->toBe('full');

        $this->clock->modify('2026-12-14 04:00:00 UTC');
        $r = $sweep->run('due');
        expect($r['executed'])->toBe(1)->and($r['status'])->toBe('completed');
        $c = svConn($x['conn']);
        expect($c->service_level)->toBe('restricted')->and((int) $c->state_version)->toBe(1)->and($c->sync_status)->toBe('pending')->and(svActiveHolds($x['conn']))->toBe(['billing_overdue' => 'restricted']);
        expect(svCommands($x['conn']))->toBe(['enable_secret', 'set_profile', 'disconnect_session']);

        // the same day again changes nothing
        expect($sweep->run('due')['run_id'])->toBe($r['run_id']);
        expect(DB::connection('tenant')->table('connection_holds')->count())->toBe(1);

        // the router is told, then the line is known to be in sync
        app(NetworkCommands::class)->runDue();
        $c = svConn($x['conn']);
        expect($c->sync_status)->toBe('in_sync')->and($c->actual_level)->toBe('restricted')
            ->and(collect($this->fake->executed)->firstWhere('command', 'set_profile')['payload']['profile'])->toBe('restricted');
        expect(DB::connection('tenant')->table('sms_messages')->where('template_code', 'restricted')->count())->toBe(1);
    });
});

it('moves a restricted line up to disabled after the escalation days, and back to full when it is paid', function () {
    svIn($this->t, function () {
        $x = svCustomer($this->owner, $this->pkg, $this->router, 'rafi01');
        $sweep = app(SuspensionSweep::class);
        $this->clock->modify('2026-12-14 04:00:00 UTC');
        $sweep->run('due');
        $this->clock->modify('2026-12-20 04:00:00 UTC');
        $sweep->run('due');
        expect(svConn($x['conn'])->service_level)->toBe('restricted');
        $this->clock->modify('2026-12-21 04:00:00 UTC');
        $sweep->run('due');
        expect(svConn($x['conn'])->service_level)->toBe('disabled')->and(svActiveHolds($x['conn']))->toBe(['billing_overdue' => 'disabled']);

        $owed = (int) DB::connection('tenant')->table('invoices')->where('connection_id', $x['conn'])->value('total_minor');
        app(PaymentService::class)->receive($this->owner, $x['customer'], $owed, 'bkash', 'manual', $this->bkash, 'pay-1', 'TRXPAID001');
        app(Reactivation::class)->forCustomer($x['customer'], 'payment');
        $c = svConn($x['conn']);
        expect($c->service_level)->toBe('full')->and(svActiveHolds($x['conn']))->toBe([]);
        $last = DB::connection('tenant')->table('network_commands')->where('connection_id', $x['conn'])->where('state_version', $c->state_version)->orderBy('sequence_no')->get();
        expect($last->pluck('command')->all())->toBe(['enable_secret', 'set_profile', 'disconnect_session'])->and((int) $last->first()->priority)->toBe(1);
        expect(json_decode((string) $last[1]->payload, true)['profile'])->toBe('pkg-home5');
        expect(DB::connection('tenant')->table('sms_messages')->where('template_code', 'reactivated')->count())->toBe(1);
    });
});

it('never runs an old cut-off after the customer has paid', function () {
    svIn($this->t, function () {
        $x = svCustomer($this->owner, $this->pkg, $this->router, 'rafi01');
        $this->clock->modify('2026-12-14 04:00:00 UTC');
        app(SuspensionSweep::class)->run('due');
        $old = svCommands($x['conn']);
        expect($old)->toHaveCount(3); // queued, router slow, nothing sent yet

        $owed = (int) DB::connection('tenant')->table('invoices')->where('connection_id', $x['conn'])->value('total_minor');
        app(PaymentService::class)->receive($this->owner, $x['customer'], $owed, 'bkash', 'manual', $this->bkash, 'pay-1', 'TRXPAID002');
        app(Reactivation::class)->forCustomer($x['customer'], 'payment');
        expect(DB::connection('tenant')->table('network_commands')->where('connection_id', $x['conn'])->where('state_version', 1)->where('status', 'superseded')->count())->toBe(3);

        app(NetworkCommands::class)->runDue();
        $profiles = collect($this->fake->executed)->where('command', 'set_profile')->map(fn ($e) => $e['payload']['profile'])->values()->all();
        expect($profiles)->toBe(['pkg-home5']); // the restricted profile was never applied
        expect(svConn($x['conn'])->sync_status)->toBe('in_sync');

        // and a stale command that slipped into the queue is dropped by the runner itself
        DB::connection('tenant')->table('connections')->where('id', $x['conn'])->update(['state_version' => 9]);
        app(NetworkCommands::class)->enqueue($this->router, 'disable_secret', ['username' => 'rafi01'], 'svc:'.$x['conn'].':8:late', $x['conn'], stateVersion: 8, targetLevel: 'disabled');
        app(NetworkCommands::class)->runDue();
        expect(collect($this->fake->executed)->where('command', 'disable_secret')->count())->toBe(0)
            ->and(DB::connection('tenant')->table('network_commands')->where('command_key', 'svc:'.$x['conn'].':8:late')->value('status'))->toBe('superseded');
    });
});

it('holds an unusually large batch for a person to approve, and cuts nobody meanwhile', function () {
    svIn($this->t, function () {
        $ids = [];
        for ($i = 1; $i <= 6; $i++) {
            $ids[] = svCustomer($this->owner, $this->pkg, $this->router, 'user'.$i, '0171200000'.$i)['conn'];
        }
        $this->clock->modify('2026-12-14 04:00:00 UTC');
        $sweep = app(SuspensionSweep::class);
        $r = $sweep->run('due');
        expect($r['status'])->toBe('held_for_approval')->and($r['candidates'])->toBe(6)->and($r['executed'])->toBe(0);
        expect(DB::connection('tenant')->table('connection_holds')->count())->toBe(0);
        $run = DB::connection('tenant')->table('suspension_runs')->find($r['run_id']);
        expect(json_decode((string) $run->preview, true)['count'])->toBe(6);

        $after = $sweep->approve($this->owner, $r['run_id']);
        expect($after['status'])->toBe('approved')->and($after['executed'])->toBe(6)->and(DB::connection('tenant')->table('connection_holds')->count())->toBe(6);
        expect(fn () => $sweep->approve($this->owner, $r['run_id']))->toThrow(PermissionException::class);
    });
});

it('skips exempt, promised and in-outage lines, and a day off adds nothing', function () {
    svIn($this->t, function () {
        $a = svCustomer($this->owner, $this->pkg, $this->router, 'exempt1', '01711000001');
        $b = svCustomer($this->owner, $this->pkg, $this->router, 'promise1', '01711000002');
        $svc = app(ServiceActions::class);
        $this->clock->modify('2026-12-14 04:00:00 UTC');
        $svc->exempt($this->owner, $a['conn'], 'Government office, signed letter', '2027-01-31');
        $svc->promise($this->owner, $b['conn'], '2026-12-18', 'Salary on the 17th');

        $r = app(SuspensionSweep::class)->run('due');
        expect($r['executed'])->toBe(0)->and($r['skipped'])->toBe(['exempt' => 1, 'promise' => 1]);

        // an exemption needs a reason, a future end date, and cannot be hidden
        expect(fn () => $svc->exempt($this->owner, $a['conn'], 'x', '2027-01-31'))->toThrow(PermissionException::class);
        expect(fn () => $svc->exempt($this->owner, $a['conn'], 'A proper reason here', '2026-12-01'))->toThrow(PermissionException::class);

        // outage in the area: nobody is cut for unpaid bills while it lasts
        $svc->revokeExemption($this->owner, (int) DB::connection('tenant')->table('suspension_exemptions')->value('id'));
        $svc->cancelPromise($this->owner, (int) DB::connection('tenant')->table('promises')->value('id'));
        $outage = $svc->openOutage($this->owner, 'Fibre cut at the north POP');
        $this->clock->modify('2026-12-15 04:00:00 UTC');
        expect(app(SuspensionSweep::class)->run('due')['skipped'])->toBe(['outage' => 2]);
        $svc->closeOutage($this->owner, $outage);
        $this->clock->modify('2026-12-16 04:00:00 UTC');
        expect(app(SuspensionSweep::class)->run('due')['executed'])->toBe(2);

        // a weekday off: nothing new is added
        app(SettingsService::class)->set('suspend.weekdays_off', S::Tenant, 0, '5'); // Friday
        $c = svCustomer($this->owner, $this->pkg, $this->router, 'late1', '01711000003');
        $this->clock->modify('2026-12-25 04:00:00 UTC'); // a Friday
        expect(app(SuspensionSweep::class)->run('due')['status'])->toBe('day_off');
    });
});

it('lets a promise keep the line on, and the ladder starts again if it is broken', function () {
    svIn($this->t, function () {
        $x = svCustomer($this->owner, $this->pkg, $this->router, 'rafi01');
        $this->clock->modify('2026-12-14 04:00:00 UTC');
        app(SuspensionSweep::class)->run('due');
        expect(svConn($x['conn'])->service_level)->toBe('restricted');

        app(ServiceActions::class)->promise($this->owner, $x['conn'], '2026-12-17', 'Will pay Thursday');
        expect(svConn($x['conn'])->service_level)->toBe('full')->and(svActiveHolds($x['conn']))->toBe(['billing_overdue' => 'restricted']);
        // the invoice itself never changed
        expect(DB::connection('tenant')->table('invoices')->where('connection_id', $x['conn'])->value('status'))->toBe('issued');

        // not on the day, and the same promise cannot be stacked
        expect(fn () => app(ServiceActions::class)->promise($this->owner, $x['conn'], '2026-12-19'))->toThrow(PermissionException::class);

        $this->clock->modify('2026-12-18 04:00:00 UTC');
        expect(app(ServiceActions::class)->closeExpiredPromises())->toBe(['kept' => 0, 'broken' => 1]);
        $c = svConn($x['conn']);
        expect($c->service_level)->toBe('restricted')->and(DB::connection('tenant')->table('promises')->value('status'))->toBe('broken');
    });
});

it('can defer a hold on part payment, and puts it back if the rest never comes', function () {
    svIn($this->t, function () {
        app(SettingsService::class)->set('reactivate.required_paid', S::Tenant, 0, 'min_percent');
        $x = svCustomer($this->owner, $this->pkg, $this->router, 'rafi01');
        $this->clock->modify('2026-12-14 04:00:00 UTC');
        app(SuspensionSweep::class)->run('due');

        $owed = (int) DB::connection('tenant')->table('invoices')->where('connection_id', $x['conn'])->value('total_minor');
        app(PaymentService::class)->receive($this->owner, $x['customer'], intdiv($owed, 3), 'bkash', 'manual', $this->bkash, 'pay-1', 'TRXPART001');
        app(Reactivation::class)->forCustomer($x['customer'], 'payment');
        expect(svConn($x['conn'])->service_level)->toBe('restricted'); // a third is under the 50% bar

        app(PaymentService::class)->receive($this->owner, $x['customer'], intdiv($owed, 3), 'bkash', 'manual', $this->bkash, 'pay-2', 'TRXPART002');
        app(Reactivation::class)->forCustomer($x['customer'], 'payment');
        expect(svConn($x['conn'])->service_level)->toBe('full')->and(svActiveHolds($x['conn']))->toBe(['billing_overdue' => 'restricted']); // the hold stays, its effect waits
        expect(DB::connection('tenant')->table('sms_messages')->where('template_code', 'partial_restore')->count())->toBe(1);

        $this->clock->modify('2026-12-22 04:00:00 UTC'); // past the 7 days
        app(Reactivation::class)->maintain($x['conn'], 'nightly');
        expect(svConn($x['conn'])->service_level)->toBe('restricted');
        expect(DB::connection('tenant')->table('connection_holds')->whereNull('cleared_at')->value('deferred_until'))->toBeNull();
    });
});

it('keeps a manual block after the bill is paid, and says why', function () {
    svIn($this->t, function () {
        $x = svCustomer($this->owner, $this->pkg, $this->router, 'rafi01');
        $this->clock->modify('2026-12-14 04:00:00 UTC');
        app(SuspensionSweep::class)->run('due');
        app(ServiceActions::class)->block($this->owner, $x['conn'], 'Abuse complaint 118', 'disabled');
        expect(svConn($x['conn'])->service_level)->toBe('disabled');

        $owed = (int) DB::connection('tenant')->table('invoices')->where('connection_id', $x['conn'])->value('total_minor');
        app(PaymentService::class)->receive($this->owner, $x['customer'], $owed, 'bkash', 'manual', $this->bkash, 'pay-1', 'TRXPAID003');
        app(Reactivation::class)->forCustomer($x['customer'], 'payment');
        expect(svConn($x['conn'])->service_level)->toBe('disabled')->and(svActiveHolds($x['conn']))->toBe(['manual_admin' => 'disabled']);
        expect(DB::connection('tenant')->table('sms_messages')->where('template_code', 'blocked_other_reason')->count())->toBe(1);

        app(ServiceActions::class)->unblock($this->owner, $x['conn']);
        expect(svConn($x['conn'])->service_level)->toBe('full');
    });
});

it('pauses a line and brings it back on the date, and a recharge line gets its days back', function () {
    svIn($this->t, function () {
        $x = svCustomer($this->owner, $this->pkg, $this->router, 'rafi01');
        $svc = app(ServiceActions::class);
        $svc->pause($this->owner, $x['conn'], '2026-12-17', 'Travelling');
        $c = svConn($x['conn']);
        expect($c->status)->toBe('paused')->and($c->service_level)->toBe('disabled')->and(svCommands($x['conn']))->toBe(['disable_secret', 'disconnect_session']);
        expect(fn () => $svc->pause($this->owner, $x['conn'], '2027-09-01'))->toThrow(PermissionException::class);

        $this->clock->modify('2026-12-16 04:00:00 UTC');
        expect($svc->resumePaused())->toBe(0);
        $this->clock->modify('2026-12-17 04:00:00 UTC');
        expect($svc->resumePaused())->toBe(1)->and(svConn($x['conn'])->status)->toBe('active')->and(svConn($x['conn'])->service_level)->toBe('full');

        // validity-billed line: the days away are added to the paid time
        $r = svCustomer($this->owner, $this->pkg, $this->router, 'rech01', '01711000009');
        DB::connection('tenant')->table('connections')->where('id', $r['conn'])->update(['billing_type' => 'recharge', 'expires_on' => '2026-12-31', 'paid_until' => '2026-12-31']);
        $svc->pause($this->owner, $r['conn'], '2026-12-27');
        $this->clock->modify('2026-12-27 04:00:00 UTC');
        $svc->resumePaused();
        expect(svConn($r['conn'])->expires_on)->toBe('2027-01-10'); // 10 days away (17th to 27th)
    });
});

it('does not cut people who pay through a number we cannot hear from, until the owner must decide', function () {
    svIn($this->t, function () {
        $x = svCustomer($this->owner, $this->pkg, $this->router, 'rafi01');
        app(PaymentService::class)->receive($this->owner, $x['customer'], 1_000, 'bkash', 'manual', $this->bkash, 'old-1', 'TRXOLD0001');
        DB::connection('tenant')->table('sms_forwarder_devices')->insert(['name' => 'Phone A', 'money_account_id' => $this->bkash, 'token_hash' => str_repeat('a', 64), 'last_seen_at' => '2026-12-14 00:00:00', 'is_active' => true, 'created_at' => '2026-12-01 00:00:00']);
        $this->clock->modify('2026-12-14 12:00:00 UTC'); // silent for 12 hours: over the 6 hour mark
        expect(app(SuspensionSweep::class)->run('due')['skipped'])->toBe(['ingestion_unhealthy' => 1]);

        $this->clock->modify('2026-12-17 04:00:00 UTC'); // silent for days: past the 48 hour pause, the gate lets go
        $r = app(SuspensionSweep::class)->run('due');
        expect($r['executed'])->toBe(1);
    });
});

it('waits for the warning text before the first limit, but only so long', function () {
    svIn($this->t, function () {
        app(SettingsService::class)->set('suspend.require_warning_sent', S::Tenant, 0, true);
        $x = svCustomer($this->owner, $this->pkg, $this->router, 'rafi01');
        $sweep = app(SuspensionSweep::class);
        $this->clock->modify('2026-12-13 04:00:00 UTC');
        $sweep->run('due'); // the eve: the warning is queued
        expect(DB::connection('tenant')->table('sms_messages')->where('template_code', 'pre_restrict_warning')->count())->toBe(1);
        DB::connection('tenant')->table('sms_messages')->where('template_code', 'pre_restrict_warning')->update(['status' => 'sent']);
        $this->clock->modify('2026-12-14 04:00:00 UTC');
        expect($sweep->run('due')['executed'])->toBe(1); // warned, so it goes ahead

        // a customer who was never warned (no phone) is spared for two runs, then treated as everyone else
        $n = svCustomer($this->owner, $this->pkg, $this->router, 'nophone1', '01711000077');
        DB::connection('tenant')->table('customers')->where('id', $n['customer'])->update(['phone' => '']);
        $this->clock->modify('2026-12-15 04:00:00 UTC');
        expect($sweep->run('due')['skipped'])->toBe(['no_warning' => 1]);
        $this->clock->modify('2026-12-16 04:00:00 UTC');
        expect($sweep->run('due')['skipped'])->toBe(['no_warning' => 1]);
        $this->clock->modify('2026-12-17 04:00:00 UTC');
        expect($sweep->run('due')['executed'])->toBe(1);
    });
});

it('records the decision but sends nothing to a router we do not own', function () {
    svIn($this->t, function () {
        DB::connection('tenant')->table('routers')->where('id', $this->router)->update(['mode' => 'shadow', 'write_owner' => 'legacy']);
        $x = svCustomer($this->owner, $this->pkg, $this->router, 'rafi01');
        $this->clock->modify('2026-12-14 04:00:00 UTC');
        app(SuspensionSweep::class)->run('due');
        app(NetworkCommands::class)->runDue();
        expect($this->fake->executed)->toBe([])->and(svConn($x['conn'])->service_level)->toBe('restricted')->and(svConn($x['conn'])->sync_status)->toBe('unknown');
        expect(svCommands($x['conn'], 'skipped_shadow'))->toHaveCount(3);
    });
});

it('changes package now with a pro rata charge, or from next month at the new price', function () {
    svIn($this->t, function () {
        $x = svCustomer($this->owner, $this->pkg, $this->router, 'rafi01');
        $changes = app(PackageChanges::class);
        $owed = (int) DB::connection('tenant')->table('invoices')->where('connection_id', $x['conn'])->value('total_minor');
        app(PaymentService::class)->receive($this->owner, $x['customer'], $owed, 'bkash', 'manual', $this->bkash, 'pay-1', 'TRXPKG0001');

        // 7 Dec: 25 days left of 31, price gap 300: 300 x 25/31 = 241.9 -> 242 taka
        $q = $changes->quote($this->owner, $x['conn'], $this->pkg2, 'immediate');
        expect($q['adjustment_minor'])->toBe(24_200);
        $changes->change($this->owner, $x['conn'], $this->pkg2, 'immediate');
        expect((int) svConn($x['conn'])->package_id)->toBe($this->pkg2)
            ->and(DB::connection('tenant')->table('invoices')->where('connection_id', $x['conn'])->where('type', 'adjustment')->value('total_minor'))->toBe(24_200);
        $profiles = DB::connection('tenant')->table('network_commands')->where('connection_id', $x['conn'])->where('command', 'set_profile')->get()->map(fn ($c) => json_decode((string) $c->payload, true)['profile'])->all();
        expect($profiles)->toBe(['pkg-home10']);

        // next month: scheduled, priced into the January invoice, applied on the 1st
        $changes->change($this->owner, $x['conn'], $this->pkg, 'next_cycle');
        $this->clock->modify('2026-12-27 04:00:00 UTC');
        $id = app(InvoiceService::class)->generateFor($x['conn']);
        expect((int) DB::connection('tenant')->table('invoices')->find($id)->total_minor)->toBe(50_000);
        expect(DB::connection('tenant')->table('scheduled_package_changes')->where('status', 'scheduled')->value('priced_invoice_id'))->toBe($id);
        expect($changes->applyScheduled())->toBe(0);
        $this->clock->modify('2027-01-01 04:00:00 UTC');
        expect($changes->applyScheduled())->toBe(1)->and((int) svConn($x['conn'])->package_id)->toBe($this->pkg);
        // once it is on an invoice it cannot be quietly dropped
        expect(fn () => $changes->cancelScheduled($this->owner, 1))->toThrow(PermissionException::class);
    });
});

it('refuses a package change when money is overdue, and the same package twice', function () {
    svIn($this->t, function () {
        $x = svCustomer($this->owner, $this->pkg, $this->router, 'rafi01');
        $this->clock->modify('2026-12-20 04:00:00 UTC');
        $changes = app(PackageChanges::class);
        expect(fn () => $changes->change($this->owner, $x['conn'], $this->pkg2, 'immediate'))->toThrow(PermissionException::class);
        expect(fn () => $changes->change($this->owner, $x['conn'], $this->pkg, 'next_cycle'))->toThrow(PermissionException::class);
    });
});

it('runs a small support desk: open, assign, comment, close', function () {
    svIn($this->t, function () {
        $x = svCustomer($this->owner, $this->pkg, $this->router, 'rafi01');
        $tickets = app(Tickets::class);
        $id = $tickets->create($this->owner, $x['customer'], 'No internet since morning', 'Red light on the ONU', 'no_internet', 'high', $x['conn']);
        expect(DB::connection('tenant')->table('tickets')->find($id)->ticket_no)->toBe('TKT-00001');
        $tickets->assign($this->owner, $id, $this->owner);
        $tickets->comment($this->owner, $id, 'Technician on the way');
        expect($tickets->show($this->owner, $id)['comments'])->toHaveCount(1)->and($tickets->list($this->owner))->toHaveCount(1);
        $tickets->close($this->owner, $id);
        expect($tickets->list($this->owner))->toHaveCount(0)->and($tickets->list($this->owner, 'closed'))->toHaveCount(1);
        expect(fn () => $tickets->close($this->owner, $id))->toThrow(PermissionException::class);
        expect(fn () => $tickets->create($this->owner, $x['customer'], '  '))->toThrow(PermissionException::class);
    });
});

it('forces a sync by queueing the whole picture again under a new version', function () {
    svIn($this->t, function () {
        $x = svCustomer($this->owner, $this->pkg, $this->router, 'rafi01');
        app(ServiceActions::class)->forceSync($this->owner, $x['conn']);
        expect((int) svConn($x['conn'])->state_version)->toBe(1)->and(svCommands($x['conn']))->toBe(['enable_secret', 'set_profile', 'disconnect_session']);
        app(NetworkCommands::class)->runDue();
        expect(svConn($x['conn'])->sync_status)->toBe('in_sync');
        $types = collect(app(ConnectionStateService::class)->timeline($x['conn']))->pluck('type')->all();
        expect($types)->toContain('force_sync');
    });
});

it('says nothing about a bill when a line is blocked by staff for another reason', function () {
    svIn($this->t, function () {
        $x = svCustomer($this->owner, $this->pkg, $this->router, 'rafi01');
        app(ServiceActions::class)->block($this->owner, $x['conn'], 'Abuse complaint 118', 'disabled');
        expect(svConn($x['conn'])->service_level)->toBe('disabled')
            ->and(DB::connection('tenant')->table('sms_messages')->whereIn('template_code', ['restricted', 'disabled'])->count())->toBe(0);
    });
});

it('shows a limited customer what they owe from a signed link, and turns "I have paid" into a ticket', function () {
    svIn($this->t, function () {
        $x = svCustomer($this->owner, $this->pkg, $this->router, 'rafi01');
        $uuid = (string) svConn($x['conn'])->uuid;
        $links = app(PayLinks::class);
        expect($links->url($uuid))->toContain('/pay/'.$uuid)->toContain('signature=');

        $page = $links->page($uuid);
        $owed = (int) DB::connection('tenant')->table('invoices')->where('connection_id', $x['conn'])->value('total_minor');
        expect($page['owed_minor'])->toBe($owed)->and($page['accounts'][0]['number'])->toBe('01711111111');

        $links->claim($uuid, 'TRX9ABC123', 'bkash');
        $t = DB::connection('tenant')->table('tickets')->first();
        expect($t->source)->toBe('customer')->and($t->category)->toBe('billing')->and($t->body)->toContain('TRX9ABC123');
        expect(fn () => $links->claim($uuid, 'no spaces allowed!', 'bkash'))->toThrow(PermissionException::class);
        expect(fn () => $links->page('00000000-0000-0000-0000-000000000000'))->toThrow(PermissionException::class);
    });
});
