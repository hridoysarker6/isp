<?php

declare(strict_types=1);

use App\Domain\Tenancy\NoTenantContext;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\Isolation\Fixtures\IsoJob;
use Tests\Isolation\Fixtures\IsoNote;
use Tests\Isolation\Support;

beforeEach(function () {
    config(['cache.default' => 'database']);
    $this->a = Support::makeTenant('a')->toCurrent();
    $this->b = Support::makeTenant('b')->toCurrent();
    $this->ctx = app(TenantContext::class);
});

it('fails closed when the tenant connection is used without a context', function () {
    IsoNote::query()->count();
})->throws(NoTenantContext::class);

it('keeps each tenant data in its own database', function () {
    $this->ctx->run($this->a, fn () => IsoNote::create(['body' => 'secret-a']));

    expect($this->ctx->run($this->b, fn () => IsoNote::count()))->toBe(0)
        ->and($this->ctx->run($this->a, fn () => IsoNote::count()))->toBe(1);
});

it('restores the previous context after run()', function () {
    $this->ctx->run($this->a, function () {
        $this->ctx->run($this->b, fn () => expect($this->ctx->current()->slug)->toBe('b'));
        expect($this->ctx->current()->slug)->toBe('a');
    });
    expect($this->ctx->has())->toBeFalse();
});

it('isolates cache and locks by tenant prefix', function () {
    $this->ctx->run($this->a, function () {
        Cache::put('k', 'from-a', 60);
        expect(Cache::lock('l', 10)->get())->toBeTrue();
    });

    $this->ctx->run($this->b, function () {
        expect(Cache::get('k'))->toBeNull()
            ->and(Cache::lock('l', 10)->get())->toBeTrue();
    });
    $this->ctx->run($this->a, fn () => expect(Cache::get('k'))->toBe('from-a'));
});

it('isolates the storage disk by tenant', function () {
    $this->ctx->run($this->a, fn () => Storage::disk('tenant')->put('nid.txt', 'a'));

    $this->ctx->run($this->b, fn () => expect(Storage::disk('tenant')->exists('nid.txt'))->toBeFalse());
    $this->ctx->run($this->a, function () {
        expect(Storage::disk('tenant')->exists('nid.txt'))->toBeTrue();
        Storage::disk('tenant')->deleteDirectory('');
    });
});

it('restores tenant models in the right database when a job is processed', function () {
    config(['queue.default' => 'database']);

    $note = $this->ctx->run($this->a, function () {
        $note = IsoNote::create(['body' => 'job-a']);
        IsoJob::dispatch($note);

        return $note;
    });
    $this->ctx->run($this->b, fn () => IsoNote::create(['body' => 'job-b']));

    // Tenant B has a note with the same id; the job must still read tenant A's.
    $this->ctx->run($this->b, fn () => DB::connection('tenant')->table('notes')->update(['id' => $note->id]));

    $this->artisan('queue:work', ['--once' => true, '--stop-when-empty' => true]);

    expect(IsoJob::$seen)->toBe('job-a')
        ->and($this->ctx->has())->toBeFalse();
});

it('identifies the tenant from the host only', function () {
    Route::middleware('tenant')->get('/__who', fn () => app(TenantContext::class)->current()->slug);

    $this->get('http://a.isp.test/__who')->assertOk()->assertSee('a');
    $this->get('http://b.isp.test/__who')->assertOk()->assertSee('b');
    $this->get('http://unknown.isp.test/__who')->assertNotFound();
    $this->get('http://a.isp.test/__who', ['X-Tenant' => 'b'])->assertSee('a');
});

it('keeps an open transaction when the same tenant is re-entered (queue events do this)', function () {
    $this->ctx->run($this->a, function () {
        DB::connection('tenant')->transaction(function () {
            IsoNote::create(['body' => 'in-tx']);
            $this->ctx->switchTo($this->a); // same tenant: must not purge the connection
            expect(DB::connection('tenant')->transactionLevel())->toBe(1);
        });
        expect(IsoNote::count())->toBe(1);
    });
});

it('refuses to switch to another tenant inside an open transaction', function () {
    $this->ctx->run($this->a, function () {
        DB::connection('tenant')->transaction(fn () => $this->ctx->switchTo($this->b));
    });
})->throws(LogicException::class, 'open tenant DB transaction');
