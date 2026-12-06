<?php

declare(strict_types=1);

use App\Domain\Service\ServiceStateResolver;
use Carbon\CarbonImmutable;

function ssHold(string $reason, string $level, ?string $deferred = null, ?string $expires = null): array
{
    return ['reason_code' => $reason, 'level' => $level, 'deferred_until' => $deferred, 'expires_at' => $expires];
}

$now = CarbonImmutable::parse('2026-12-10 04:00:00', 'UTC');

it('is full with no holds, and a line that is not running is left alone', function () use ($now) {
    $r = new ServiceStateResolver;
    expect($r->resolve('active', [], $now)->level)->toBe('full');
    expect($r->resolve('pending', [], $now)->noop)->toBeTrue();
    expect($r->resolve('terminated', [ssHold('billing_overdue', 'restricted')], $now)->noop)->toBeTrue();
});

it('takes the harshest level of every hold that counts, for every combination', function () use ($now) {
    $r = new ServiceStateResolver;
    $rank = ['full' => 0, 'restricted' => 1, 'disabled' => 2];
    $menu = [ssHold('billing_overdue', 'restricted'), ssHold('manual_admin', 'disabled'), ssHold('kyc_pending', 'restricted'), ssHold('fraud_hold', 'restricted')];
    for ($mask = 0; $mask < 16; $mask++) {
        $holds = [];
        $want = 'full';
        foreach ($menu as $i => $h) {
            if (($mask >> $i) & 1) {
                $holds[] = $h;
                $want = $rank[$h['level']] > $rank[$want] ? $h['level'] : $want;
            }
        }
        $got = $r->resolve('active', $holds, $now);
        expect($got->level)->toBe($want)->and(count($got->reasons))->toBe(count($holds));
    }
});

it('leaves a migration hold alone: no command at all', function () use ($now) {
    $s = (new ServiceStateResolver)->resolve('active', [ssHold('migration_hold', 'restricted'), ssHold('billing_overdue', 'disabled')], $now);
    expect($s->noop)->toBeTrue();
});

it('lets a promise lift a hold until its date, and tells when it bites again', function () use ($now) {
    $s = (new ServiceStateResolver)->resolve('active', [ssHold('billing_overdue', 'restricted', '2026-12-12 18:00:00')], $now);
    expect($s->level)->toBe('full')->and($s->reasons)->toBe([])->and($s->nextChangeAt?->format('Y-m-d H:i:s'))->toBe('2026-12-12 18:00:00');
    // after the date the same hold counts
    $later = CarbonImmutable::parse('2026-12-13 04:00:00', 'UTC');
    expect((new ServiceStateResolver)->resolve('active', [ssHold('billing_overdue', 'restricted', '2026-12-12 18:00:00')], $later)->level)->toBe('restricted');
});

it('ignores a hold that has run out, and a deferral does not hide a harsher hold', function () use ($now) {
    $r = new ServiceStateResolver;
    expect($r->resolve('active', [ssHold('manual_admin', 'disabled', null, '2026-12-09 00:00:00')], $now)->level)->toBe('full');
    expect($r->resolve('active', [ssHold('billing_overdue', 'restricted', '2026-12-20 00:00:00'), ssHold('manual_admin', 'disabled')], $now)->level)->toBe('disabled');
});

it('keeps a paused line off whatever else is true', function () use ($now) {
    expect((new ServiceStateResolver)->resolve('paused', [], $now)->level)->toBe('disabled');
});

it('climbs the ladder by the chosen preset', function () {
    expect(ServiceStateResolver::ladderLevel('both', 0, 7))->toBe('restricted')
        ->and(ServiceStateResolver::ladderLevel('both', 6, 7))->toBe('restricted')
        ->and(ServiceStateResolver::ladderLevel('both', 7, 7))->toBe('disabled')
        ->and(ServiceStateResolver::ladderLevel('restricted_profile', 400, 7))->toBe('restricted')
        ->and(ServiceStateResolver::ladderLevel('disable_secret', 0, 7))->toBe('disabled');
    expect(ServiceStateResolver::harsher('disabled', 'restricted'))->toBeTrue()->and(ServiceStateResolver::harsher('full', 'restricted'))->toBeFalse();
});
