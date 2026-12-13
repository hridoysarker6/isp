<?php

declare(strict_types=1);

use App\Domain\Platform\PlatformUser;
use App\Domain\Saas\SaasPlan;
use App\Domain\Saas\SaasSubscription;
use App\Domain\Tenancy\Applications\ApplicationService;
use App\Domain\Tenancy\Applications\TenantApplication;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

const AP_PASS = 'platform-pass-12345';

function apForm(array $over = []): array
{
    return $over + ['isp_name' => 'Acme Net', 'slug' => 'ap-acme', 'owner_name' => 'Rahim', 'owner_phone' => '01712345678', 'owner_email' => 'rahim@ap-acme.test',
        'password' => 'long-enough-pass-1', 'password_confirmation' => 'long-enough-pass-1'];
}

/** @return list<string> bodies of the mails sent so far */
function apMails(): array
{
    // Bodies are quoted-printable (long lines are wrapped with "="), so decode before looking for text.
    return array_map(fn ($m) => quoted_printable_decode($m->getOriginalMessage()->toString()), Mail::mailer('array')->getSymfonyTransport()->messages()->all());
}

function apToken(): string
{
    preg_match('#/register/verify/([A-Za-z0-9]+)#', implode("\n", apMails()), $m);

    return $m[1] ?? '';
}

beforeEach(function () {
    config(['cache.default' => 'database', 'tenancy.central_host' => 'admin.isp.test', 'mail.default' => 'array']);
    $this->owner = PlatformUser::query()->create(['name' => 'Owner', 'email' => 'ap-owner@platform.test', 'role' => 'owner', 'password' => AP_PASS, 'status' => 'active']);
    $this->support = PlatformUser::query()->create(['name' => 'Support', 'email' => 'ap-support@platform.test', 'role' => 'support', 'password' => AP_PASS, 'status' => 'active']);
    $this->plan = SaasPlan::query()->create(['code' => 'ap-starter', 'name' => 'Starter', 'price_minor' => 0, 'billing_period' => 'monthly', 'is_active' => true]);
    $this->admin = fn (string $p = '') => 'http://admin.isp.test/'.ltrim($p, '/');
    $this->site = fn (string $p = '') => 'http://isp.test/'.ltrim($p, '/');
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    foreach (Tenant::query()->whereIn('slug', ['ap-acme', 'ap-cli'])->get() as $t) {
        DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$t->db_name.'`');
        DB::connection('central')->statement("DROP USER IF EXISTS '{$t->db_user}'@'%'");
        SaasSubscription::query()->where('tenant_id', $t->id)->delete();
    }
    TenantApplication::query()->whereIn('owner_email', ['rahim@ap-acme.test', 'other@ap-acme.test'])->delete();
    DB::connection('central')->table('platform_audit_logs')->whereIn('action', ['tenant_application.approved', 'tenant_application.rejected', 'tenant_application.retry'])->delete();
    $this->plan->delete();
    PlatformUser::query()->whereIn('email', ['ap-owner@platform.test', 'ap-support@platform.test'])->delete();
});

it('takes an application, sends the confirmation mail, and creates nothing else', function () {
    $this->get(($this->site)('register'))->assertOk()->assertInertia(fn ($p) => $p->component('register/Register'));

    $this->post(($this->site)('register'), apForm())->assertRedirect(($this->site)('register/sent'));

    $app = TenantApplication::query()->where('owner_email', 'rahim@ap-acme.test')->firstOrFail();
    expect($app->status)->toBe('pending_email')
        ->and($app->password_hash)->not->toContain('long-enough-pass')
        ->and(Tenant::query()->where('slug', 'ap-acme')->exists())->toBeFalse() // no database, no domain yet
        ->and(apToken())->not->toBe('');
});

it('refuses bad, reserved and taken names, and a second open application for one email', function () {
    $svc = app(ApplicationService::class);
    expect($svc->slugProblem('Ab'))->toBe('invalid')->and($svc->slugProblem('a--b'))->toBe('invalid')->and($svc->slugProblem('admin'))->toBe('reserved')
        ->and($svc->slugProblem('ap-acme'))->toBeNull();

    $this->post(($this->site)('register'), apForm())->assertSessionHasNoErrors();
    expect($svc->slugProblem('ap-acme'))->toBe('taken'); // held by the open application
    $this->post(($this->site)('register'), apForm(['owner_email' => 'other@ap-acme.test']))->assertSessionHasErrors('slug');
    $this->post(($this->site)('register'), apForm(['slug' => 'ap-acme-2']))->assertSessionHasErrors('owner_email');
    $this->post(($this->site)('register'), apForm(['owner_phone' => '12345', 'owner_email' => 'other@ap-acme.test', 'slug' => 'ap-acme-3']))->assertSessionHasErrors('owner_phone');
    $this->post(($this->site)('register'), apForm(['password_confirmation' => 'different-pass-123', 'owner_email' => 'other@ap-acme.test', 'slug' => 'ap-acme-3']))->assertSessionHasErrors('password');

    $this->getJson(($this->site)('register/slug?slug=admin'))->assertJson(['problem' => 'reserved']);
    $this->getJson(($this->site)('register/slug?slug=ap-free'))->assertJson(['problem' => null]);
});

it('ignores a bot that fills the hidden field', function () {
    $this->post(($this->site)('register'), apForm(['website' => 'http://spam.test']))->assertRedirect(($this->site)('register/sent'));
    expect(TenantApplication::query()->where('owner_email', 'rahim@ap-acme.test')->exists())->toBeFalse();
});

it('moves to review only after the emailed link is used, once', function () {
    $this->post(($this->site)('register'), apForm());
    $token = apToken();

    $this->get(($this->site)('register/verify/not-a-token'))->assertInertia(fn ($p) => $p->where('kind', 'invalid'));
    $this->get(($this->site)("register/verify/{$token}"))->assertInertia(fn ($p) => $p->where('kind', 'verified'));
    expect(TenantApplication::query()->where('owner_email', 'rahim@ap-acme.test')->value('status'))->toBe('pending_review');
    $this->get(($this->site)("register/verify/{$token}"))->assertInertia(fn ($p) => $p->where('kind', 'invalid'));
});

it('lets only a platform owner approve, then builds the ISP, starts its trial and tells the owner', function () {
    $this->post(($this->site)('register'), apForm());
    $this->get(($this->site)('register/verify/'.apToken()));
    $app = TenantApplication::query()->where('owner_email', 'rahim@ap-acme.test')->firstOrFail();

    $this->get(($this->admin)('applications'))->assertRedirect(($this->admin)('login'));
    $this->actingAs($this->support, 'platform')->post(($this->admin)("applications/{$app->id}/approve"))->assertForbidden();
    expect(Tenant::query()->where('slug', 'ap-acme')->exists())->toBeFalse();

    $this->actingAs($this->owner, 'platform')->get(($this->admin)('applications'))->assertOk()->assertInertia(fn ($p) => $p->component('central/Applications')->has('applications', 1));
    $this->actingAs($this->owner, 'platform')->post(($this->admin)("applications/{$app->id}/approve"))->assertRedirect("/applications/{$app->id}");

    $tenant = Tenant::query()->where('slug', 'ap-acme')->firstOrFail();
    $app->refresh();
    expect($app->status)->toBe('active')->and($app->tenant_id)->toBe($tenant->id)
        ->and($tenant->status)->toBe('trial')
        ->and(DB::connection('central')->table('tenant_domains')->where('tenant_id', $tenant->id)->value('domain'))->toBe('ap-acme.isp.test')
        ->and(SaasSubscription::query()->where('tenant_id', $tenant->id)->value('status'))->toBe('trialing');

    // The owner account exists in the new ISP's own database, with the password given at sign-up.
    app(TenantContext::class)->run($tenant->toCurrent(), function () {
        $u = DB::connection('tenant')->table('users')->where('email', 'rahim@ap-acme.test')->first();
        expect($u)->not->toBeNull()->and(Hash::check('long-enough-pass-1', (string) $u->password))->toBeTrue();
    });
    expect(implode("\n", apMails()))->toContain('http://ap-acme.isp.test/login');

    $this->actingAs($this->owner, 'platform')->get(($this->admin)("applications/{$app->id}"))->assertOk()
        ->assertInertia(fn ($p) => $p->component('central/ApplicationShow')->where('progress.0.step', 'create_database')->where('progress.0.status', 'done'));
    expect(DB::connection('central')->table('platform_audit_logs')->where('action', 'tenant_application.approved')->count())->toBe(1);

    // A decision is made once.
    $this->actingAs($this->owner, 'platform')->post(($this->admin)("applications/{$app->id}/approve"))->assertSessionHasErrors('action');
});

it('rejects with a reason, mails it, and never creates the ISP', function () {
    $this->post(($this->site)('register'), apForm());
    $this->get(($this->site)('register/verify/'.apToken()));
    $app = TenantApplication::query()->where('owner_email', 'rahim@ap-acme.test')->firstOrFail();

    $this->actingAs($this->owner, 'platform')->post(($this->admin)("applications/{$app->id}/reject"), ['reason' => ''])->assertSessionHasErrors('reason');
    $this->actingAs($this->owner, 'platform')->post(($this->admin)("applications/{$app->id}/reject"), ['reason' => 'Trade licence missing'])->assertRedirect();

    expect($app->refresh()->status)->toBe('rejected')->and(Tenant::query()->where('slug', 'ap-acme')->exists())->toBeFalse()
        ->and(implode("\n", apMails()))->toContain('Trade licence missing');
    // The name is free again.
    expect(app(ApplicationService::class)->slugProblem('ap-acme'))->toBeNull();
});

it('cannot approve an application whose email was never confirmed', function () {
    $this->post(($this->site)('register'), apForm());
    $app = TenantApplication::query()->where('owner_email', 'rahim@ap-acme.test')->firstOrFail();

    $this->actingAs($this->owner, 'platform')->post(($this->admin)("applications/{$app->id}/approve"))->assertSessionHasErrors('action');
    expect(Tenant::query()->where('slug', 'ap-acme')->exists())->toBeFalse();
});

it('creates an ISP from the command line with the same steps', function () {
    $this->artisan('tenant:create', ['name' => 'CLI Net', 'slug' => 'ap-cli', 'email' => 'boss@ap-cli.test', '--phone' => '01712345678', '--password' => 'long-enough-pass-1'])->assertSuccessful();
    $t = Tenant::query()->where('slug', 'ap-cli')->firstOrFail();
    expect($t->status)->toBe('active'); // no application, so no trial is started on the side

    $this->artisan('tenant:create', ['name' => 'Again', 'slug' => 'ap-cli', 'email' => 'x@ap-cli.test', '--phone' => '01712345679', '--password' => 'long-enough-pass-1'])->assertFailed();
    $this->artisan('tenant:create', ['name' => 'Short', 'slug' => 'ap-short', 'email' => 'x@ap-cli.test', '--phone' => '01712345679', '--password' => 'short'])->assertFailed();
});
