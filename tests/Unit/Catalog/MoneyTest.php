<?php

declare(strict_types=1);

use App\Modules\Catalog\DTOs\Money;

it('stores integer minor units and normalized ISO currency code', function (): void {
    $money = new Money(1500, 'usd');

    expect($money->amountMinor)->toBe(1500)
        ->and($money->currency)->toBe('USD');
});

it('rejects negative money amounts and invalid currency codes', function (): void {
    expect(fn (): Money => new Money(-1, 'USD'))->toThrow(InvalidArgumentException::class)
        ->and(fn (): Money => new Money(100, 'US'))->toThrow(InvalidArgumentException::class)
        ->and(fn (): Money => new Money(100, 'USDD'))->toThrow(InvalidArgumentException::class);
});

it('computes percentage discounts using integer half-up rounding without floats', function (
    int $amountMinor,
    int $percent,
    int $expectedDiscount,
): void {
    $money = new Money($amountMinor, 'USD');

    expect($money->percentageHalfUp($percent)->amountMinor)->toBe($expectedDiscount);
})->with([
    'exact division (10% of 1000)' => [1000, 10, 100],
    'below half rounds down (10% of 333 = 33.3)' => [333, 10, 33],
    'exact half rounds up (10% of 335 = 33.5)' => [335, 10, 34],
    'above half rounds up (15% of 999 = 149.85)' => [999, 15, 150],
    'smallest half rounds up (50% of 1 = 0.5)' => [1, 50, 1],
    'just under half rounds down (49% of 1 = 0.49)' => [1, 49, 0],
    '100% discount' => [777, 100, 777],
    '0% discount' => [777, 0, 0],
]);

it('rejects currency mismatches when adding or subtracting', function (): void {
    $usd = new Money(1000, 'USD');
    $eur = new Money(500, 'EUR');

    expect(fn (): Money => $usd->add($eur))->toThrow(InvalidArgumentException::class)
        ->and(fn (): Money => $usd->subtract($eur))->toThrow(InvalidArgumentException::class);
});
