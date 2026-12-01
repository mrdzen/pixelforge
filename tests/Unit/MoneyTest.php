<?php

use App\Support\Money;

it('parses exact USD strings without floats', function (string $usd, int $nano) {
    expect(Money::parseUsd($usd)->nano)->toBe($nano);
})->with([
    ['0.373875000', 373_875_000],
    ['0.169080000', 169_080_000],
    ['12', 12_000_000_000],
    ['0.1', 100_000_000],
    ['0.000000001', 1],
    ['-0.5', -500_000_000],
]);

it('rejects USD strings that are not exact decimals with at most 9 places', function (string $usd) {
    Money::parseUsd($usd);
})->throws(InvalidArgumentException::class)->with([
    '0.0000000001', '1e3', '', ' 1', '1,5', '1.', '.5', 'abc',
]);

it('converts a rate per 1M tokens into whole nanodollars per token', function (string $rate, int $nano) {
    expect(Money::ratePerToken($rate))->toBe($nano);
})->with([
    ['5.00', 5_000],
    ['10.00', 10_000],
    ['40.00', 40_000],
    ['12.50', 12_500],
    ['0.001', 1],
    ['7', 7_000],
    ['1.2500', 1_250],
]);

it('rejects rates with more than 3 decimals or a bad format', function (string $rate) {
    Money::ratePerToken($rate);
})->throws(InvalidArgumentException::class)->with([
    '1.2345', '0.0001', '-1.00', '1e2', '', '12,50',
]);

it('formats the exact amount with 9 decimals', function (int $nano, string $exact) {
    expect(Money::ofNano($nano)->exact())->toBe($exact);
})->with([
    [373_875_000, '0.373875000'],
    [12_000_000_001, '12.000000001'],
    [0, '0.000000000'],
    [-5, '-0.000000005'],
]);

it('rounds amounts the user pays up to 4 decimals', function (int $nano, string $formatted) {
    expect(Money::ofNano($nano)->formatRoundedUp())->toBe($formatted);
})->with([
    [86_300_000, '$0.0863'],
    [86_300_001, '$0.0864'],
    [1, '$0.0001'],
    [0, '$0.0000'],
    [467_343_750, '$0.4674'],
    [12_345_000_000, '$12.3450'],
]);

it('rounds balances down to 4 decimals', function (int $nano, string $formatted) {
    expect(Money::ofNano($nano)->formatRoundedDown())->toBe($formatted);
})->with([
    [86_399_999, '$0.0863'],
    [5_000_000_000, '$5.0000'],
    [0, '$0.0000'],
    [-1, '-$0.0001'],
    [-100_000, '-$0.0001'],
]);

it('shapes an amount for the browser as strings only', function () {
    expect(Money::ofNano(86_325_000)->toAmount(roundUp: true))
        ->toBe(['formatted' => '$0.0864', 'exact' => '0.086325000'])
        ->and(Money::ofNano(86_325_000)->toAmount(roundUp: false))
        ->toBe(['formatted' => '$0.0863', 'exact' => '0.086325000']);
});

it('turns database sums into integers', function (int|string|null $sum, int $nano) {
    expect(Money::fromDatabaseSum($sum)->nano)->toBe($nano);
})->with([
    ['123456789012', 123_456_789_012],
    ['-5', -5],
    [42, 42],
    [null, 0],
]);

it('rejects a database sum that is not an integer', function () {
    Money::fromDatabaseSum('1.5');
})->throws(InvalidArgumentException::class);

it('does integer arithmetic and comparisons', function () {
    $a = Money::ofNano(300);
    $b = Money::ofNano(500);

    expect($a->plus($b)->nano)->toBe(800)
        ->and($a->minus($b)->nano)->toBe(-200)
        ->and($a->minus($b)->isNegative())->toBeTrue()
        ->and($a->negate()->nano)->toBe(-300)
        ->and($a->lessThan($b))->toBeTrue()
        ->and($a->equals(Money::ofNano(300)))->toBeTrue()
        ->and(Money::zero()->isZero())->toBeTrue();
});

it('shows exact amounts unrounded, with the sign before the dollar', function (int $nano, string $formatted, string $exact) {
    expect(Money::ofNano($nano)->toExactAmount())->toBe(['formatted' => $formatted, 'exact' => $exact]);
})->with([
    [373_875_000, '$0.373875000', '0.373875000'],
    [1, '$0.000000001', '0.000000001'],
    [0, '$0.000000000', '0.000000000'],
    [-13_011_500, '-$0.013011500', '-0.013011500'],
]);
