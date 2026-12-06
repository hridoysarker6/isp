<?php

declare(strict_types=1);

use App\Domain\Api\OpenApiCommand;
use App\Domain\Auth\Http\EnsureSessionIsValid;
use App\Domain\Auth\TenantUser;
use App\Domain\Settings\ScopeType;
use App\Domain\Settings\SettingsService;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

function apiTenant(): Tenant
{
    return app(TenantRegistrar::class)->register('API-A', 'api-a', new ProvisioningInput('Boss', 'boss@api-a.test', Hash::make('correct-horse-battery')))->refresh();
}

beforeEach(function () {
    config(['cache.default' => 'database']);
    app()->instance(ClockInterface::class, new MockClock('2026-12-06 08:00:00 UTC'));
    $this->t = apiTenant();
    $this->owner = app(TenantContext::class)->run($this->t->toCurrent(), fn () => TenantUser::query()->firstOrFail());
    $this->session = [EnsureSessionIsValid::SESSION_TENANT => $this->t->uuid];
    $this->api = fn (string $p) => 'http://api-a.isp.test/api/v1/'.$p;
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('answers errors as problem+json with a correlation id', function () {
    $r = $this->getJson(($this->api)('me'), ['X-Correlation-Id' => 'trace-abc-12345']);
    $r->assertUnauthorized()->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'auth.unauthenticated')->assertJsonPath('status', 401)->assertJsonPath('correlation_id', 'trace-abc-12345');
    expect($r->headers->get('X-Correlation-Id'))->toBe('trace-abc-12345');

    $this->actingAs($this->owner)->withSession($this->session)->getJson(($this->api)('nope'))->assertNotFound()->assertJsonPath('code', 'resource.not_found');
});

it('serves the signed-in user and a cursor-paginated staff list', function () {
    $this->actingAs($this->owner)->withSession($this->session)->getJson(($this->api)('me'))
        ->assertOk()->assertJsonPath('data.email', 'boss@api-a.test')->assertJsonPath('data.abilities.can_manage_users', true);

    app(TenantContext::class)->run($this->t->toCurrent(), function () {
        foreach (range(1, 4) as $i) {
            DB::connection('tenant')->table('users')->insert(['name' => "S{$i}", 'email' => "s{$i}@api-a.test", 'password' => 'x']);
        }
    });

    $first = $this->actingAs($this->owner)->withSession($this->session)->getJson(($this->api)('staff?limit=2'))->assertOk()->json();
    expect($first['data'])->toHaveCount(2)->and($first['meta']['next_cursor'])->not->toBeNull()->and($first['data'][0])->not->toHaveKey('id');

    $second = $this->actingAs($this->owner)->withSession($this->session)->getJson(($this->api)('staff?limit=2&cursor='.$first['meta']['next_cursor']))->json();
    $third = $this->actingAs($this->owner)->withSession($this->session)->getJson(($this->api)('staff?limit=2&cursor='.$second['meta']['next_cursor']))->json();
    expect($third['data'])->toHaveCount(1)->and($third['meta']['next_cursor'])->toBeNull();
    $emails = array_merge(array_column($first['data'], 'email'), array_column($second['data'], 'email'), array_column($third['data'], 'email'));
    expect($emails)->toHaveCount(5)->and(array_unique($emails))->toHaveCount(5);

    $this->actingAs($this->owner)->withSession($this->session)->getJson(($this->api)('staff?cursor=garbage'))->assertStatus(400)->assertJsonPath('code', 'request.bad_cursor');
});

it('refuses a user without users.manage on the API with permission.denied', function () {
    $low = app(TenantContext::class)->run($this->t->toCurrent(), function () {
        $id = DB::connection('tenant')->table('users')->insertGetId(['name' => 'N', 'email' => 'n@api-a.test', 'password' => 'x']);

        return TenantUser::query()->findOrFail($id);
    });
    $this->actingAs($low)->withSession($this->session)->getJson(($this->api)('staff'))->assertForbidden()->assertJsonPath('code', 'permission.denied');
});

it('replays the same answer for the same Idempotency-Key and rejects a changed body', function () {
    $hits = 0;
    Route::middleware(['web', 'tenant', 'auth', 'session.valid', 'idempotent'])->prefix('api/v1')->post('probe', function () use (&$hits) {
        $hits++;

        return response()->json(['n' => $hits], 201);
    });
    $post = fn (array $body, ?string $key = 'k-1') => $this->actingAs($this->owner)->withSession($this->session)
        ->postJson(($this->api)('probe'), $body, $key === null ? [] : ['Idempotency-Key' => $key]);

    $post(['a' => 1], null)->assertStatus(400)->assertJsonPath('code', 'idempotency.key_required');

    $first = $post(['a' => 1])->assertCreated()->assertJsonPath('n', 1);
    $again = $post(['a' => 1])->assertCreated()->assertJsonPath('n', 1)->assertHeader('Idempotent-Replayed', 'true');
    expect($hits)->toBe(1);
    $post(['a' => 2])->assertStatus(422)->assertJsonPath('code', 'idempotency.key_reuse');
    $post(['a' => 1], 'k-2')->assertCreated()->assertJsonPath('n', 2);
});

it('frees the key when the handler fails so the client can retry', function () {
    $calls = 0;
    Route::middleware(['web', 'tenant', 'auth', 'session.valid', 'idempotent'])->prefix('api/v1')->post('flaky', function () use (&$calls) {
        $calls++;
        if ($calls === 1) {
            throw new RuntimeException('boom');
        }

        return response()->json(['ok' => true]);
    });
    $go = fn () => $this->actingAs($this->owner)->withSession($this->session)->postJson(($this->api)('flaky'), [], ['Idempotency-Key' => 'retry-1']);

    $go()->assertStatus(500)->assertJsonPath('code', 'server.error');
    $go()->assertOk()->assertJsonPath('ok', true);
});

it('limits requests per tenant and user', function () {
    app(TenantContext::class)->run($this->t->toCurrent(), fn () => app(SettingsService::class)->set('api.rate_limit_per_min', ScopeType::Tenant, ScopeType::TENANT_ID, 10, null, $this->owner->id));
    foreach (range(1, 10) as $i) {
        $r = $this->actingAs($this->owner)->withSession($this->session)->getJson(($this->api)('me'))->assertOk();
        expect($r->headers->get('X-RateLimit-Limit'))->toBe('10');
    }
    $this->actingAs($this->owner)->withSession($this->session)->getJson(($this->api)('me'))->assertStatus(429)->assertJsonPath('code', 'rate_limit.exceeded');
});

it('builds an OpenAPI document from the routes', function () {
    $doc = app(OpenApiCommand::class)->document(app('router'));
    expect($doc['paths'])->toHaveKeys(['/api/v1/me', '/api/v1/staff'])
        ->and($doc['paths']['/api/v1/staff']['get']['parameters'][0]['name'])->toBe('limit')
        ->and($doc['components']['schemas'])->toHaveKey('Problem');
});
