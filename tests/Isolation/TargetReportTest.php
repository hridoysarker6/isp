<?php

declare(strict_types=1);

use App\Domain\Auth\Http\EnsureSessionIsValid;
use App\Domain\Auth\TenantUser;
use App\Domain\Core\Customers;
use App\Domain\Core\TargetsAndDiscounts;
use App\Domain\Permissions\PermissionException;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Provisioning\ProvisioningInput;
use App\Domain\Tenancy\Provisioning\TenantRegistrar;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

function trIn(Tenant $t, Closure $fn): mixed
{
    return app(TenantContext::class)->run($t->toCurrent(), $fn);
}

function trPay(int $customerId, int $amount, string $date, string $status = 'completed', int $refunded = 0): void
{
    $k = bin2hex(random_bytes(6));
    DB::connection('tenant')->table('payments')->insert([
        'uuid' => (string) Str::uuid(), 'receipt_no' => 'R-'.$k, 'customer_id' => $customerId, 'amount_minor' => $amount,
        'method' => 'cash', 'channel' => 'counter', 'money_account_id' => 1, 'status' => $status, 'idempotency_key' => 'k-'.$k,
        'received_at' => $date.' 10:00:00', 'business_date' => $date, 'refunded_minor' => $refunded, 'created_at' => $date.' 10:00:00', 'updated_at' => $date.' 10:00:00',
    ]);
}

beforeEach(function () {
    config(['cache.default' => 'database']);
    // 7 December 2026: 7 of 31 days have passed
    app()->instance(ClockInterface::class, new MockClock('2026-12-07 08:00:00 UTC'));
    $this->t = app(TenantRegistrar::class)->register('TR', 'tr-a', new ProvisioningInput('Boss', 'boss@tr-a.test', Hash::make('correct-horse-battery')))->refresh();
    $this->owner = trIn($this->t, fn () => TenantUser::query()->where('email', 'boss@tr-a.test')->firstOrFail());
    trIn($this->t, function () {
        $this->c1 = app(Customers::class)->create($this->owner->id, ['name' => 'Karim', 'phone' => '01712345678'])['id'];
        $this->c2 = app(Customers::class)->create($this->owner->id, ['name' => 'Rahim', 'phone' => '01712345679'])['id'];
    });
});

afterEach(function () {
    app(TenantContext::class)->switchTo(null);
    DB::connection('central')->statement('DROP DATABASE IF EXISTS `'.$this->t->db_name.'`');
    DB::connection('central')->statement("DROP USER IF EXISTS '{$this->t->db_user}'@'%'");
});

it('counts real collection (net of refunds, completed only, this month only) and judges the pace', function () {
    trIn($this->t, function () {
        trPay($this->c1, 100_000, '2026-12-03');
        trPay($this->c2, 50_000, '2026-12-05', refunded: 10_000);
        trPay($this->c1, 999_000, '2026-12-04', status: 'reversed');
        trPay($this->c1, 777_000, '2026-11-30');

        $d = app(TargetsAndDiscounts::class);
        $d->setTarget($this->owner->id, '2026-12', 0, 'collection_minor', 1_000_000);
        $d->setTarget($this->owner->id, '2026-12', 0, 'new_customers', 2);
        $d->setTarget($this->owner->id, '2026-12', 0, 'active_customers', 100);
        $rows = collect($d->progress($this->owner->id, '2026-12'))->keyBy('metric');

        // 100,000 + 50,000 - 10,000 refunded; the reversed payment and November's do not count
        expect($rows['collection_minor'])->toMatchArray(['actual' => 140_000, 'target' => 1_000_000, 'percent' => 14, 'days_left' => 24]);
        // should be at 1,000,000 * 7 / 31 = 225,806 by now, so 140,000 is behind; 140,000 * 31 / 7 = 620,000 projected
        expect($rows['collection_minor']['expected'])->toBe(225_806)->and($rows['collection_minor']['projected'])->toBe(620_000)->and($rows['collection_minor']['status'])->toBe('behind');
        // both customers joined today; 2 of 2 reaches the target
        expect($rows['new_customers'])->toMatchArray(['actual' => 2, 'status' => 'achieved', 'percent' => 100]);
        expect($rows['active_customers']['status'])->not->toBe('achieved');
    });
});

it('splits collection by branch, and reports past and coming months', function () {
    trIn($this->t, function () {
        $db = DB::connection('tenant');
        $db->table('branches')->insert(['code' => 'B2', 'name' => 'Second', 'created_at' => now(), 'updated_at' => now()]);
        $b = (int) $db->table('branches')->where('code', 'B2')->value('id');
        $db->table('customers')->where('id', $this->c2)->update(['branch_id' => $b]);
        trPay($this->c1, 30_000, '2026-12-02');
        trPay($this->c2, 20_000, '2026-12-02');
        trPay($this->c2, 40_000, '2026-11-10');

        $d = app(TargetsAndDiscounts::class);
        $d->setTarget($this->owner->id, '2026-12', $b, 'collection_minor', 20_000);
        $d->setTarget($this->owner->id, '2026-11', 0, 'collection_minor', 90_000);
        $d->setTarget($this->owner->id, '2027-01', 0, 'collection_minor', 5_000);

        $branch = $d->progress($this->owner->id, '2026-12')[0];
        expect($branch)->toMatchArray(['branch' => 'Second', 'actual' => 20_000, 'status' => 'achieved']);

        $history = collect($d->history($this->owner->id, '2026-12', 3));
        expect($history->pluck('period')->all())->toBe(['2026-12', '2026-11', '2026-10']);
        // November is over: 40,000 against 90,000 is missed
        expect($history[1]['rows'][0])->toMatchArray(['actual' => 40_000, 'target' => 90_000, 'status' => 'missed']);
        expect($history[2]['rows'])->toBe([]);
        // a future month has not started
        expect($d->progress($this->owner->id, '2027-01')[0])->toMatchArray(['actual' => 0, 'status' => 'upcoming', 'expected' => 0]);
        expect(fn () => $d->history($this->owner->id, '2026-13'))->toThrow(PermissionException::class);
    });
});

it('shows the report page with pace and history', function () {
    trIn($this->t, fn () => app(TargetsAndDiscounts::class)->setTarget($this->owner->id, '2026-12', 0, 'new_customers', 5));
    $this->actingAs($this->owner)->withSession([EnsureSessionIsValid::SESSION_TENANT => $this->t->uuid])
        ->get('http://tr-a.isp.test/admin/targets?period=2026-12')->assertOk()
        ->assertInertia(fn ($p) => $p->component('admin/Targets')
            ->where('targets.0.status', 'on_track')->where('targets.0.actual', 2)
            ->has('history', 6)->where('history.0.period', '2026-12'));
});
