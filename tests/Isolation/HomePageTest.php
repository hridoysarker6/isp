<?php

declare(strict_types=1);

beforeEach(function () {
    config(['tenancy.central_host' => 'admin.isp.test', 'tenancy.base_domain' => 'isp.test']);
});

it('serves the public front page on the base domain without a login', function () {
    $this->get('http://isp.test/')->assertOk()->assertInertia(fn ($p) => $p->component('Home')->where('baseDomain', 'isp.test')->has('trialDays'));
});

it('keeps the front page off the admin host and off ISP hosts', function () {
    $this->get('http://admin.isp.test/')->assertRedirect(); // to the platform login, not the marketing page
    $this->get('http://nobody.isp.test/')->assertNotFound(); // an unknown ISP is still a 404
});
