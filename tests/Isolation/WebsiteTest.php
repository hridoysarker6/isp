<?php

declare(strict_types=1);

use App\Domain\Auth\Http\EnsureSessionIsValid;
use App\Domain\Auth\TenantUser;
use App\Domain\Core\Packages;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    config(['cache.default' => 'database']);
    $this->t = app(TenantRegistrar::class)->register('SITE-A', 'site-a', new ProvisioningInput('Boss', 'boss@site-a.test', Hash::make('correct-horse-battery')))->refresh();
    [$this->owner, $this->ids] = app(TenantContext::class)->run($this->t->toCurrent(), function () {
        $owner = TenantUser::query()->firstOrFail();
        $packages = app(Packages::class);

        return [$owner, [
            'home' => $packages->create((int) $owner->id, 'HOME10', 'Home 10', 'pppoe', 10_000, 10_000, 50_000),
            'office' => $packages->create((int) $owner->id, 'OFF50', 'Office 50', 'corporate', 50_000, 50_000, 500_000),
        ]];
    });
    $this->session = [EnsureSessionIsValid::SESSION_TENANT => $this->t->uuid];
    $this->form = [
        'published' => true, 'display_name' => 'Site A Net', 'accent' => 'blue', 'slogan' => 'Fast and near', 'about' => 'About us', 'price_note' => '',
        'services' => [['title' => 'Fibre', 'description' => 'To the home'], ['title' => '', 'description' => 'dropped']],
        'phone' => '01700000000', 'whatsapp' => '', 'email' => '', 'address' => '', 'hours' => '', 'facebook' => '', 'hidden_packages' => [$this->ids['office']],
    ];
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    File::deleteDirectory(storage_path('app/tenants/'.$this->t->uuid));
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('shows visitors the saved page with only the packages the ISP chose', function () {
    $this->actingAs($this->owner)->withSession($this->session)
        ->put('http://site-a.isp.test/admin/website', $this->form)->assertSessionHasNoErrors();
    auth()->logout();

    $this->get('http://site-a.isp.test/')->assertOk()->assertInertia(fn ($p) => $p->component('site/Landing')
        ->where('signedIn', false)
        ->where('site.slogan', 'Fast and near')
        ->has('site.services', 1)
        ->has('site.packages', 1)
        ->where('site.packages.0.name', 'Home 10')
        ->where('site.packages.0.price_minor', 50_000)
        ->missing('site.hidden_packages')
        ->where('branding.display_name', 'Site A Net'));
});

it('shows areas, local servers, questions and the highlighted package', function () {
    $extra = [
        'featured_package' => $this->ids['home'],
        'areas' => ['Mirpur 10', ' ', 'Mirpur 10', 'Pallabi'],
        'local_links' => [
            ['title' => 'Live TV', 'url' => 'http://10.10.10.10:8080', 'kind' => 'live_tv'],
            ['title' => '', 'url' => 'http://dropped.test', 'kind' => 'movie'],
        ],
        'faqs' => [['question' => 'How fast is setup?', 'answer' => 'Within 24 hours.'], ['question' => 'No answer', 'answer' => '']],
    ];
    $this->actingAs($this->owner)->withSession($this->session)
        ->put('http://site-a.isp.test/admin/website', $extra + $this->form)->assertSessionHasNoErrors();
    auth()->logout();

    $this->get('http://site-a.isp.test/')->assertOk()->assertInertia(fn ($p) => $p->component('site/Landing')
        ->where('site.featured_package', $this->ids['home'])
        ->where('site.areas', ['Mirpur 10', 'Pallabi'])
        ->has('site.local_links', 1)
        ->where('site.local_links.0.kind', 'live_tv')
        ->has('site.faqs', 1));

    // highlighting a package the page hides highlights nothing
    $this->actingAs($this->owner)->withSession($this->session)
        ->put('http://site-a.isp.test/admin/website', ['featured_package' => $this->ids['office']] + $extra + $this->form)->assertSessionHasNoErrors();
    auth()->logout();
    $this->get('http://site-a.isp.test/')->assertInertia(fn ($p) => $p->where('site.featured_package', null));
});

it('goes straight to the staff screens when the page is switched off', function () {
    $this->actingAs($this->owner)->withSession($this->session)
        ->put('http://site-a.isp.test/admin/website', ['published' => false] + $this->form)->assertSessionHasNoErrors();

    $this->get('http://site-a.isp.test/')->assertRedirect('http://site-a.isp.test/dashboard');
});

it('keeps guests and unsafe links out', function () {
    $this->get('http://site-a.isp.test/admin/website')->assertRedirect();
    $this->put('http://site-a.isp.test/admin/website', $this->form)->assertRedirect();
    $this->actingAs($this->owner)->withSession($this->session)
        ->put('http://site-a.isp.test/admin/website', ['facebook' => 'javascript:alert(1)'] + $this->form)->assertSessionHasErrors('facebook');
    $this->actingAs($this->owner)->withSession($this->session)
        ->put('http://site-a.isp.test/admin/website', ['local_links' => [['title' => 'X', 'url' => 'javascript:alert(1)', 'kind' => 'movie']]] + $this->form)
        ->assertSessionHasErrors('local_links.0.url');
});

it('takes a logo, serves it to visitors, and removes it again', function () {
    $as = fn () => $this->actingAs($this->owner)->withSession($this->session);
    $this->get('http://site-a.isp.test/site/logo')->assertNotFound();

    $as()->post('http://site-a.isp.test/admin/website/logo', ['logo' => UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>')])
        ->assertSessionHasErrors('logo');
    $as()->post('http://site-a.isp.test/admin/website/logo', ['logo' => UploadedFile::fake()->image('logo.png', 200, 80)])->assertSessionHasNoErrors();

    $url = null;
    $as()->get('http://site-a.isp.test/')->assertInertia(function ($p) use (&$url) {
        $url = $p->toArray()['props']['branding']['logo_url'];
    });
    expect($url)->toStartWith('/site/logo?v=');
    auth()->logout();
    $this->get('http://site-a.isp.test'.$url)->assertOk()->assertHeader('Content-Type', 'image/png');

    $as()->delete('http://site-a.isp.test/admin/website/logo')->assertSessionHasNoErrors();
    $this->get('http://site-a.isp.test/site/logo')->assertNotFound();
});
