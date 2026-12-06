<?php

declare(strict_types=1);

use App\Domain\Ledger\Money;

it('rounds half away from zero, symmetric for negatives', function (int $a, int $b, int $c, int $expected) {
    expect(Money::mulDivRoundInt($a, $b, $c))->toBe($expected);
})->with([
    'doc example 50000*12/31 = 19354.84' => [50000, 12, 31, 19355],
    'positive half' => [1, 1, 2, 1],
    'negative half' => [-1, 1, 2, -1],
    'negative half via denominator' => [1, 1, -2, -1],
    'two negatives cancel' => [-1, -1, 2, 1],
    'below half' => [1, 1, 3, 0],
    'negative below half' => [-1, 1, 3, 0],
    'exact' => [10, 3, 5, 6],
    'zero' => [0, 5, 7, 0],
]);

it('does arithmetic in minor units', function () {
    $a = Money::ofMinor(500);
    expect($a->plus(Money::ofMinor(23))->minor)->toBe(523)
        ->and($a->minus(Money::ofMinor(600))->isNegative())->toBeTrue()
        ->and($a->mulDivRound(5, 100)->minor)->toBe(25)
        ->and($a->negated()->abs()->equals($a))->toBeTrue();
});

it('refuses to overflow 64 bits instead of going float', function () {
    Money::ofMinor(PHP_INT_MAX)->plus(Money::ofMinor(1));
})->throws(OverflowException::class);

it('refuses overflow in multiplication and division by zero', function () {
    expect(fn () => Money::mulDivRoundInt(PHP_INT_MAX, 2, 1))->toThrow(OverflowException::class)
        ->and(fn () => Money::mulDivRoundInt(1, 1, 0))->toThrow(InvalidArgumentException::class);
});
