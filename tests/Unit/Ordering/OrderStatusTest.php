<?php

declare(strict_types=1);

use App\Modules\Ordering\Enums\OrderStatus;
use App\Modules\Ordering\Exceptions\InvalidOrderTransitionException;

it('allows only valid order status transitions and rejects all others', function (
    OrderStatus $from,
    OrderStatus $to,
    bool $allowed,
): void {
    expect($from->canTransitionTo($to))->toBe($allowed);

    if ($allowed) {
        $from->assertCanTransitionTo($to);
    } else {
        expect(fn () => $from->assertCanTransitionTo($to))
            ->toThrow(InvalidOrderTransitionException::class);
    }
})->with(function (): array {
    $valid = [
        'pending->paid' => true,
        'pending->expired' => true,
        'pending->cancelled' => true,
        'expired->paid' => true,
        'expired->refund_required' => true,
        'cancelled->refund_required' => true,
    ];

    $cases = [];
    foreach (OrderStatus::cases() as $from) {
        foreach (OrderStatus::cases() as $to) {
            $key = "{$from->value}->{$to->value}";
            $cases[$key] = [$from, $to, isset($valid[$key])];
        }
    }

    return $cases;
});
