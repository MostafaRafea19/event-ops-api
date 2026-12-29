<?php

declare(strict_types=1);

use App\Exceptions\InvalidEventPayloadException;
use App\Services\OrderPaidSchemaValidator;

it('accepts a valid order.paid v1 payload', function (): void {
    $validator = new OrderPaidSchemaValidator(dirname(__DIR__, 2).'/schemas/order.paid.v1.schema.json');

    $payload = json_encode([
        'message_id' => '11111111-2222-4333-8444-555555555555',
        'event_type' => 'order.paid',
        'schema_version' => 1,
        'occurred_at' => '2026-07-01T12:00:00Z',
        'tenant_id' => 1,
        'data' => [
            'order_id' => 42,
            'order_number' => 'ORD-ABC12345',
            'event_id' => 9,
            'customer_email' => 'buyer@example.com',
            'currency' => 'USD',
            'total_minor' => 5000,
            'paid_at' => '2026-07-01T12:00:00Z',
            'item_count' => 2,
        ],
    ], JSON_THROW_ON_ERROR);

    $parsed = $validator->validate($payload);

    expect($parsed['message_id'])->toBe('11111111-2222-4333-8444-555555555555')
        ->and($parsed['data']['order_id'])->toBe(42);
});

it('rejects malformed JSON and schema violations', function (string $raw): void {
    $validator = new OrderPaidSchemaValidator(dirname(__DIR__, 2).'/schemas/order.paid.v1.schema.json');

    expect(fn () => $validator->validate($raw))->toThrow(InvalidEventPayloadException::class);
})->with([
    'malformed json' => ['{not-json'],
    'missing data' => [json_encode([
        'message_id' => '11111111-2222-4333-8444-555555555555',
        'event_type' => 'order.paid',
        'schema_version' => 1,
        'occurred_at' => '2026-07-01T12:00:00Z',
        'tenant_id' => 1,
    ], JSON_THROW_ON_ERROR)],
    'wrong schema version' => [json_encode([
        'message_id' => '11111111-2222-4333-8444-555555555555',
        'event_type' => 'order.paid',
        'schema_version' => 2,
        'occurred_at' => '2026-07-01T12:00:00Z',
        'tenant_id' => 1,
        'data' => [
            'order_id' => 42,
            'order_number' => 'ORD-ABC12345',
            'event_id' => 9,
            'customer_email' => 'buyer@example.com',
            'currency' => 'USD',
            'total_minor' => 5000,
            'paid_at' => '2026-07-01T12:00:00Z',
            'item_count' => 2,
        ],
    ], JSON_THROW_ON_ERROR)],
]);
