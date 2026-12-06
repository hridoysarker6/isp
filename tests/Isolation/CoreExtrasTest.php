<?php

declare(strict_types=1);

use App\Domain\Auth\Http\EnsureSessionIsValid;
use App\Domain\Auth\TenantUser;
use App\Domain\Core\CustomerExtras;
use App\Domain\Core\Customers;
use App\Domain\Core\DataExport;
use App\Domain\Core\Packages;
use App\Domain\Core\TargetsAndDiscounts;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\StepUp;
use App\Domain\Settings\SettingsAdmin;
use App\Domain\Settings\SettingsResolver;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

function ceIn(Tenant $t, Closure $fn): mixed
{
    return app(TenantContext::class)->run($t->toCurrent(), $fn);
}

beforeEach(function () {
    config(['cache.default' => 'database']);
    app()->instance(ClockInterface::class, new MockClock('2026-12-07 08:00:00 UTC'));
    $this->t = app(TenantRegistrar::class)->register('CE', 'ce-a', new ProvisioningInput('Boss', 'boss@ce-a.test', Hash::make('correct-horse-battery')))->refresh();
    $this->owner = ceIn($this->t, fn () => TenantUser::query()->where('email', 'boss@ce-a.test')->firstOrFail());
    ceIn($this->t, function () {
        app(Packages::class)->create($this->owner->id, 'HOME5', 'Home 5', 'pppoe', 5_000, 5_000, 40_000);
        $made = app(Customers::class)->create($this->owner->id, ['name' => 'Karim', 'phone' => '01712345678']);
        $pkg = (int) DB::connection('tenant')->table('packages')->value('id');
        $this->cid = $made['id'];
        $this->conn = app(Customers::class)->addConnection($this->owner->id, $made['id'], $pkg, 'karim01')['id'];
    });
    $this->session = [EnsureSessionIsValid::SESSION_TENANT => $this->t->uuid];
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    Storage::disk('tenant')->deleteDirectory('kyc');
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('keeps tags, payment numbers and a connection status change, all audited', function () {
    ceIn($this->t, function () {
        $x = app(CustomerExtras::class);
        $x->setTags($this->owner->id, $this->cid, ['vip', ' vip ', 'corporate', '']);
        expect(json_decode((string) DB::connection('tenant')->table('customers')->where('id', $this->cid)->value('tags'), true))->toBe(['vip', 'corporate']);

        $x->addPaymentNumber($this->owner->id, $this->cid, 'bkash', '+8801712345678', 'own');
        expect($x->paymentNumbers($this->owner->id, $this->cid))->toHaveCount(1)->and($x->paymentNumbers($this->owner->id, $this->cid)[0]['number'])->toBe('01712345678');
        expect(fn () => $x->addPaymentNumber($this->owner->id, $this->cid, 'bkash', '01712345678'))->toThrow(PermissionException::class);
        expect(fn () => $x->addPaymentNumber($this->owner->id, $this->cid, 'nagad', '123'))->toThrow(PermissionException::class);

        $x->setConnectionStatus($this->owner->id, $this->cid, $this->conn, 'active');
        expect($x->connection($this->owner->id, $this->cid, $this->conn))->toMatchArray(['status' => 'active', 'pppoe_username' => 'karim01', 'has_password' => false]);
        $x->setConnectionStatus($this->owner->id, $this->cid, $this->conn, 'terminated');
        expect(fn () => $x->setConnectionStatus($this->owner->id, $this->cid, $this->conn, 'active'))->toThrow(PermissionException::class);
        expect(DB::connection('tenant')->table('audit_logs')->whereIn('action', ['customer.tags_changed', 'customer.payment_number_added', 'connection.status_changed'])->count())->toBe(4);
    });
});

it('stores a KYC file on the tenant disk, shows it only with the right, and audits every opening', function () {
    ceIn($this->t, function () {
        $x = app(CustomerExtras::class);
        $id = $x->uploadDocument($this->owner->id, $this->cid, 'nid_front', UploadedFile::fake()->image('nid.jpg'));
        expect($x->documents($this->owner->id, $this->cid))->toHaveCount(1);
        expect(fn () => $x->uploadDocument($this->owner->id, $this->cid, 'other', UploadedFile::fake()->create('virus.exe', 10)))->toThrow(PermissionException::class);
        expect(fn () => $x->uploadDocument($this->owner->id, $this->cid, 'other', UploadedFile::fake()->create('big.pdf', 6000)))->toThrow(PermissionException::class);

        $x->approveDocument($this->owner->id, $this->cid, $id);
        expect(fn () => $x->approveDocument($this->owner->id, $this->cid, $id))->toThrow(PermissionException::class);
        $file = $x->openDocument($this->owner->id, $this->cid, $id);
        expect(is_file($file['path']))->toBeTrue();
        expect(DB::connection('tenant')->table('audit_logs')->where('action', 'customer.kyc_viewed')->count())->toBe(1);
    });
});

it('exports every customer with its connection and needs a fresh password check over http', function () {
    $this->actingAs($this->owner)->withSession($this->session)->get('http://ce-a.isp.test/customers/export')->assertSessionHasErrors('step_up');
    ceIn($this->t, function () {
        app(StepUp::class)->grant($this->owner->id);
        $rows = iterator_to_array(app(DataExport::class)->customers($this->owner->id), false);
        expect($rows)->toHaveCount(2)->and($rows[0])->toBe(DataExport::HEADER)->and($rows[1][1])->toBe('Karim')->and($rows[1][11])->toBe('karim01');
    });
    $this->actingAs($this->owner)->withSession($this->session)->get('http://ce-a.isp.test/customers/export')->assertOk()->assertDownload();
});

it('changes a setting, applies a preset and refuses a bad value', function () {
    ceIn($this->t, function () {
        $s = app(SettingsAdmin::class);
        $s->change($this->owner->id, 'billing.due_day_offset', '15');
        expect(app(SettingsResolver::class)->int('billing.due_day_offset'))->toBe(15);
        expect(fn () => $s->change($this->owner->id, 'billing.type', 'barter'))->toThrow(PermissionException::class);
        expect(fn () => $s->change($this->owner->id, 'no.such', 'x'))->toThrow(PermissionException::class);
        $s->applyPreset($this->owner->id, 'postpaid_cycle');
        expect(app(SettingsResolver::class)->get('billing.type'))->toBe('postpaid');
        expect(collect($s->overview($this->owner->id))->pluck('group')->all())->toContain('billing', 'security');
    });
});

it('sets a target, reports progress, and keeps discount plans in order', function () {
    ceIn($this->t, function () {
        $d = app(TargetsAndDiscounts::class);
        $d->setTarget($this->owner->id, '2026-12', 0, 'new_customers', 10);
        $d->setTarget($this->owner->id, '2026-12', 0, 'new_customers', 12); // same key: replaced
        $row = $d->progress($this->owner->id, '2026-12');
        expect($row)->toHaveCount(1)->and($row[0])->toMatchArray(['target' => 12, 'actual' => 1]);
        expect(fn () => $d->setTarget($this->owner->id, '2026-13', 0, 'new_customers', 1))->toThrow(PermissionException::class);

        $d->createPlan($this->owner->id, 'staff10', 'Staff 10%', 'percent', 10, 6, true);
        expect(fn () => $d->createPlan($this->owner->id, 'STAFF10', 'dup', 'percent', 5, null, false))->toThrow(PermissionException::class);
        expect(fn () => $d->createPlan($this->owner->id, 'BAD', 'x', 'percent', 150, null, false))->toThrow(PermissionException::class);
        expect($d->plans($this->owner->id))->toHaveCount(1)->and($d->plans($this->owner->id)[0]['code'])->toBe('STAFF10');
    });
});

it('serves the new pages', function () {
    foreach (['admin/settings' => 'admin/Settings', 'admin/targets' => 'admin/Targets', "customers/{$this->cid}" => 'customers/Show', "customers/{$this->cid}/connections/{$this->conn}" => 'customers/Connection'] as $path => $component) {
        $this->actingAs($this->owner)->withSession($this->session)->get('http://ce-a.isp.test/'.$path)->assertOk()->assertInertia(fn ($p) => $p->component($component));
    }
});
