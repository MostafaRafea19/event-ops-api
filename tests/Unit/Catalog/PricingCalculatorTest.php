<?php

declare(strict_types=1);

use App\Modules\Catalog\DTOs\PricingContext;
use App\Modules\Catalog\DTOs\PricingRuleData;
use App\Modules\Catalog\Enums\PriceRuleType;
use App\Modules\Catalog\Pricing\PricingCalculator;
use Carbon\CarbonImmutable;

it('calculates base price when no rules match', function (): void {
    $calculator = PricingCalculator::default();

    $result = $calculator->calculate(new PricingContext(
        ticketTypeId: 10,
        basePriceMinor: 5000,
        currency: 'USD',
        quantity: 3,
        at: CarbonImmutable::parse('2027-01-10T12:00:00Z'),
        rules: [],
        promoCode: null,
    ));

    expect($result->baseUnitPriceMinor)->toBe(5000)
        ->and($result->effectiveUnitPriceMinor)->toBe(5000)
        ->and($result->lineSubtotalMinor)->toBe(15000)
        ->and($result->lineDiscountMinor)->toBe(0)
        ->and($result->lineTotalMinor)->toBe(15000)
        ->and($result->appliedRules)->toBe([]);
});

it('applies early-bird pricing on exact start and end boundaries in the event timezone', function (
    string $eventLocalTime,
    int $expectedUnitPrice,
): void {
    // Event is in Asia/Riyadh (UTC+3).
    // Early-bird window: 2027-02-01 00:00:00+03:00 to 2027-02-07 23:59:59+03:00
    // Stored in DB as UTC: 2027-01-31T21:00:00Z to 2027-02-07T20:59:59Z
    $startsAtUtc = CarbonImmutable::parse('2027-02-01 00:00:00', 'Asia/Riyadh')->utc();
    $endsAtUtc = CarbonImmutable::parse('2027-02-07 23:59:59', 'Asia/Riyadh')->utc();

    $earlyBird = new PricingRuleData(
        id: 1,
        type: PriceRuleType::EarlyBird,
        name: 'Early Bird Riyadh',
        ticketTypeId: 10,
        code: null,
        overridePriceMinor: 3500,
        discountPercent: null,
        startsAt: $startsAtUtc,
        endsAt: $endsAtUtc,
        isActive: true,
    );

    $atUtc = CarbonImmutable::parse($eventLocalTime, 'Asia/Riyadh')->utc();

    $result = PricingCalculator::default()->calculate(new PricingContext(
        ticketTypeId: 10,
        basePriceMinor: 5000,
        currency: 'SAR',
        quantity: 2,
        at: $atUtc,
        rules: [$earlyBird],
        promoCode: null,
    ));

    expect($result->effectiveUnitPriceMinor)->toBe($expectedUnitPrice)
        ->and($result->lineTotalMinor)->toBe($expectedUnitPrice * 2);
})->with([
    '1 second before start (event TZ)' => ['2027-01-31 23:59:59', 5000],
    'exact start boundary (event TZ)' => ['2027-02-01 00:00:00', 3500],
    'mid-window (event TZ)' => ['2027-02-04 12:00:00', 3500],
    'exact end boundary (event TZ)' => ['2027-02-07 23:59:59', 3500],
    '1 second after end (event TZ)' => ['2027-02-08 00:00:00', 5000],
]);

it('applies early-bird before percentage promo and rounds line discount half-up', function (): void {
    $now = CarbonImmutable::parse('2027-03-01T12:00:00Z');

    $rules = [
        new PricingRuleData(
            id: 1,
            type: PriceRuleType::EarlyBird,
            name: 'Early Bird',
            ticketTypeId: null,
            code: null,
            overridePriceMinor: 1115, // 3 * 1115 = 3345; 10% = 334.5 -> rounds half-up to 335
            discountPercent: null,
            startsAt: $now->subDay(),
            endsAt: $now->addDay(),
            isActive: true,
        ),
        new PricingRuleData(
            id: 2,
            type: PriceRuleType::PercentagePromo,
            name: 'VIP 10% Off',
            ticketTypeId: null,
            code: 'VIP10',
            overridePriceMinor: null,
            discountPercent: 10,
            startsAt: null,
            endsAt: null,
            isActive: true,
        ),
    ];

    $result = PricingCalculator::default()->calculate(new PricingContext(
        ticketTypeId: 10,
        basePriceMinor: 2000,
        currency: 'USD',
        quantity: 3,
        at: $now,
        rules: $rules,
        promoCode: ' vip10 ', // case-insensitive + trimmed
    ));

    expect($result->baseUnitPriceMinor)->toBe(2000)
        ->and($result->effectiveUnitPriceMinor)->toBe(1115)
        ->and($result->lineSubtotalMinor)->toBe(3345)
        ->and($result->lineDiscountMinor)->toBe(335)
        ->and($result->lineTotalMinor)->toBe(3010)
        ->and(array_column($result->appliedRules, 'type'))->toBe(['early_bird', 'percentage_promo']);
});

it('chooses the lowest override price when multiple early-bird rules match', function (): void {
    $now = CarbonImmutable::parse('2027-03-01T12:00:00Z');

    $rules = [
        new PricingRuleData(1, PriceRuleType::EarlyBird, 'Event Early Bird', null, null, 4000, null, $now->subDay(), $now->addDay(), true),
        new PricingRuleData(2, PriceRuleType::EarlyBird, 'Super Early Bird', 10, null, 3200, null, $now->subDay(), $now->addDay(), true),
        new PricingRuleData(3, PriceRuleType::EarlyBird, 'Other Ticket Early Bird', 99, null, 1000, null, $now->subDay(), $now->addDay(), true),
    ];

    $result = PricingCalculator::default()->calculate(new PricingContext(
        ticketTypeId: 10,
        basePriceMinor: 5000,
        currency: 'USD',
        quantity: 1,
        at: $now,
        rules: $rules,
        promoCode: null,
    ));

    expect($result->effectiveUnitPriceMinor)->toBe(3200);
});
