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

it('applies early-bird pricing on half-open [starts_at, ends_at) boundaries in the event timezone', function (
    string $eventLocalTime,
    int $expectedUnitPrice,
): void {
    // Event is in Asia/Riyadh (UTC+3).
    // Half-open early-bird window: [2027-02-01 00:00:00+03:00, 2027-02-08 00:00:00+03:00)
    $startsAtUtc = CarbonImmutable::parse('2027-02-01 00:00:00', 'Asia/Riyadh')->utc();
    $endsAtUtc = CarbonImmutable::parse('2027-02-08 00:00:00', 'Asia/Riyadh')->utc();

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
    'last second inside window (event TZ)' => ['2027-02-07 23:59:59', 3500],
    'exact end boundary is excluded (event TZ)' => ['2027-02-08 00:00:00', 5000],
]);

it('ignores early-bird rules that do not target a ticket type or are not lower than base price', function (
    ?int $ticketTypeId,
    int $overridePriceMinor,
): void {
    $now = CarbonImmutable::parse('2027-03-01T12:00:00Z');

    $rule = new PricingRuleData(
        id: 1,
        type: PriceRuleType::EarlyBird,
        name: 'Non-Qualifying Early Bird',
        ticketTypeId: $ticketTypeId,
        code: null,
        overridePriceMinor: $overridePriceMinor,
        discountPercent: null,
        startsAt: $now->subDay(),
        endsAt: $now->addDay(),
        isActive: true,
    );

    $result = PricingCalculator::default()->calculate(new PricingContext(
        ticketTypeId: 10,
        basePriceMinor: 5000,
        currency: 'USD',
        quantity: 1,
        at: $now,
        rules: [$rule],
        promoCode: null,
    ));

    expect($result->effectiveUnitPriceMinor)->toBe(5000)
        ->and($result->appliedRules)->toBe([]);
})->with([
    'null ticket_type_id' => [null, 3000],
    'different ticket_type_id' => [99, 3000],
    'override equal to base price' => [10, 5000],
    'override higher than base price' => [10, 6500],
]);

it('applies early-bird before percentage promo and rounds line discount half-up', function (): void {
    $now = CarbonImmutable::parse('2027-03-01T12:00:00Z');

    $rules = [
        new PricingRuleData(
            id: 1,
            type: PriceRuleType::EarlyBird,
            name: 'Early Bird',
            ticketTypeId: 10,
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
        promoCode: ' vip10 ',
    ));

    expect($result->baseUnitPriceMinor)->toBe(2000)
        ->and($result->effectiveUnitPriceMinor)->toBe(1115)
        ->and($result->lineSubtotalMinor)->toBe(3345)
        ->and($result->lineDiscountMinor)->toBe(335)
        ->and($result->lineTotalMinor)->toBe(3010)
        ->and(array_column($result->appliedRules, 'type'))->toBe(['early_bird', 'percentage_promo']);
});

it('chooses the lowest qualifying override price when multiple early-bird rules match', function (): void {
    $now = CarbonImmutable::parse('2027-03-01T12:00:00Z');

    $rules = [
        new PricingRuleData(1, PriceRuleType::EarlyBird, 'Early Bird Tier 2', 10, null, 4000, null, $now->subDay(), $now->addDay(), true),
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
