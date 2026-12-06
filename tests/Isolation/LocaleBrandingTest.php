<?php

declare(strict_types=1);

use App\Domain\Auth\Http\EnsureSessionIsValid;
use App\Domain\Auth\TenantUser;
use App\Domain\Payments\MoneyAccounts;
use App\Domain\Permissions\PermissionException;
use App\Domain\Permissions\StepUp;
use App\Domain\Settings\ScopeType;
use App\Domain\Settings\SettingsService;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

beforeEach(function () {
    config(['cache.default' => 'database']);
    app()->instance(ClockInterface::class, new MockClock('2026-12-06 08:00:00 UTC'));
    $this->t = app(TenantRegistrar::class)->register('LB-A', 'lb-a', new ProvisioningInput('Boss', 'boss@lb-a.test', Hash::make('correct-horse-battery')))->refresh();
    $this->owner = app(TenantContext::class)->run($this->t->toCurrent(), fn () => TenantUser::query()->firstOrFail());
    $this->get = fn (string $path = 'dashboard') => $this->actingAs($this->owner)->withSession([EnsureSessionIsValid::SESSION_TENANT => $this->t->uuid])->get('http://lb-a.isp.test/'.$path);
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('serves Bangla by default with the Dhaka timezone, and English when the ISP chooses it', function () {
    ($this->get)()->assertInertia(fn ($p) => $p->where('locale', 'bn')->where('timezone', 'Asia/Dhaka')
        ->where('translations.Dashboard', 'ড্যাশবোর্ড')->where('numerals', 'en'));

    Tenant::query()->whereKey($this->t->id)->update(['locale' => 'en', 'timezone' => 'Asia/Kolkata']);
    ($this->get)()->assertInertia(fn ($p) => $p->where('locale', 'en')->where('timezone', 'Asia/Kolkata')->where('translations', []));

    Tenant::query()->whereKey($this->t->id)->update(['locale' => 'fr']); // unsupported falls back to Bangla
    ($this->get)()->assertInertia(fn ($p) => $p->where('locale', 'bn'));
});

it('lets a person pick English or Bangla for their own browser, over the ISP default', function () {
    // the ISP default is Bangla; this browser asked for English: plain 0-9 digits too, even if the ISP likes Bangla digits
    $this->actingAs($this->owner)->withSession([EnsureSessionIsValid::SESSION_TENANT => $this->t->uuid])
        ->withCookie('isp_lang', 'en')->get('http://lb-a.isp.test/dashboard')
        ->assertInertia(fn ($p) => $p->where('locale', 'en')->where('translations', [])->where('numerals', 'en'));

    // an unsupported value in the cookie is ignored
    $this->flushSession();
    $this->actingAs($this->owner)->withSession([EnsureSessionIsValid::SESSION_TENANT => $this->t->uuid])
        ->withCookie('isp_lang', 'fr')->get('http://lb-a.isp.test/dashboard')
        ->assertInertia(fn ($p) => $p->where('locale', 'bn'));

    // the switch stores the choice in a cookie that lasts, and refuses a language we do not have
    $this->flushSession();
    $this->post('http://lb-a.isp.test/language', ['locale' => 'en'])->assertRedirect()->assertCookie('isp_lang');
    $this->post('http://lb-a.isp.test/language', ['locale' => 'fr'])->assertSessionHasErrors('locale');
});

it('shows messages thrown deep in the domain in the reader\'s language', function () {
    $errors = (new ViewErrorBag)->put('default', new MessageBag(['user' => ['Unknown phone.']]));
    $bn = fn (string $cookie = 'bn') => $this->actingAs($this->owner)->withSession([EnsureSessionIsValid::SESSION_TENANT => $this->t->uuid, 'errors' => $errors, 'status' => 'Phone approved.'])
        ->withCookie('isp_lang', $cookie)->get('http://lb-a.isp.test/dashboard');

    $bn()->assertInertia(fn ($p) => $p->where('errors.user', 'ফোনটি চেনা যাচ্ছে না।')->where('flash', 'ফোন অনুমোদন করা হয়েছে।'));
    $this->flushSession();
    $bn('en')->assertInertia(fn ($p) => $p->where('errors.user', 'Unknown phone.')->where('flash', 'Phone approved.'));
});

it('has a Bangla sentence for everything the screens and the server say, with the placeholders intact', function () {
    $bn = json_decode((string) file_get_contents(lang_path('bn.json')), true);
    $missing = [];

    foreach (['resources/js' => ['/\.(vue|ts)$/', ["/\\bt\\(\\s*'((?:[^'\\\\]|\\\\.)*)'/u", '/\bt\(\s*"((?:[^"\\\\]|\\\\.)*)"/u']], 'app' => ['/\.php$/', ["/\\b__\\(\\s*'((?:[^'\\\\]|\\\\.)*)'/u"]]] as $dir => [$ext, $patterns]) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($dir), FilesystemIterator::SKIP_DOTS)) as $file) {
            if (preg_match($ext, (string) $file) !== 1) {
                continue;
            }
            foreach ($patterns as $pattern) {
                preg_match_all($pattern, (string) file_get_contents((string) $file), $m);
                foreach ($m[1] as $key) {
                    isset($bn[stripslashes($key)]) || $missing[stripslashes($key)] = basename((string) $file);
                }
            }
        }
    }
    expect($missing)->toBe([]);

    foreach ($bn as $english => $bangla) {
        preg_match_all('/:[a-z]+/', (string) $english, $in);
        foreach ($in[0] as $placeholder) {
            expect($bangla)->toContain($placeholder);
        }
        // sentences are written with 0-9; the page turns them into Bangla digits when the ISP wants that
        expect(preg_match('/[০-৯]/u', (string) $bangla))->toBe(0, "Bangla digit in: {$english}");
    }
});

it('has a Bangla entry for every label the menu uses', function () {
    $bn = json_decode((string) file_get_contents(lang_path('bn.json')), true);
    foreach (['Dashboard', 'Overview', 'Administration', 'My account', 'Staff', 'Audit log', 'Profile', 'Password', 'Appearance', 'Log out'] as $label) {
        expect($bn)->toHaveKey($label);
    }
});

it('passes the ISP\'s own look to the page', function () {
    ($this->get)()->assertInertia(fn ($p) => $p->where('branding.accent', 'teal')->where('branding.logo_url', null)->where('branding.display_name', null));

    app(TenantContext::class)->run($this->t->toCurrent(), function () {
        $s = app(SettingsService::class);
        $s->set('branding.accent', ScopeType::Tenant, ScopeType::TENANT_ID, 'orange', null, $this->owner->id);
        $s->set('branding.display_name', ScopeType::Tenant, ScopeType::TENANT_ID, 'Speed Net', null, $this->owner->id);
        $s->set('branding.logo_url', ScopeType::Tenant, ScopeType::TENANT_ID, 'https://cdn.example/logo.png', null, $this->owner->id);
    });
    ($this->get)()->assertInertia(fn ($p) => $p->where('branding.accent', 'orange')->where('branding.display_name', 'Speed Net')->where('branding.logo_url', 'https://cdn.example/logo.png'));
});

it('keeps money accounts per ISP with the wallet number encrypted and masked on read', function () {
    app(TenantContext::class)->run($this->t->toCurrent(), function () {
        app(StepUp::class)->grant($this->owner->id);
        $m = app(MoneyAccounts::class);
        $m->create($this->owner->id, 'bkash-main', 'bKash personal', 'bkash', '01712345678');
        $stored = DB::connection('tenant')->table('money_accounts')->value('identifier_encrypted');

        expect($stored)->not->toContain('01712345678')
            ->and($m->list()[0]['identifier'])->toBe('017*****678')
            ->and(fn () => $m->create($this->owner->id, 'bkash-main', 'again', 'bkash'))->toThrow(PermissionException::class)
            ->and(fn () => $m->create($this->owner->id, 'x', 'x', 'crypto'))->toThrow(PermissionException::class);
    });
});

it('keeps the central cache store free of tenant prefixes', function () {
    Cache::store('central')->put('plan-lookup', 'one', 60);
    app(TenantContext::class)->run($this->t->toCurrent(), fn () => expect(Cache::store('central')->get('plan-lookup'))->toBe('one'));
    app(TenantContext::class)->switchTo(null);
});
