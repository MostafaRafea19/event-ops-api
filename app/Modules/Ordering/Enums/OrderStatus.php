<?php

declare(strict_types=1);

namespace App\Modules\Ordering\Enums;

use App\Modules\Ordering\Exceptions\InvalidOrderTransitionException;

enum OrderStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
    case Expired = 'expired';
    case Cancelled = 'cancelled';
    case RefundRequired = 'refund_required';

    public function canTransitionTo(self $target): bool
    {
        return match ($this) {
            self::Pending => in_array($target, [self::Paid, self::Expired, self::Cancelled], true),
            self::Expired => in_array($target, [self::Paid, self::RefundRequired], true),
            self::Cancelled => $target === self::RefundRequired,
            self::Paid, self::RefundRequired => false,
        };
    }

    public function assertCanTransitionTo(self $target): void
    {
        if (! $this->canTransitionTo($target)) {
            throw InvalidOrderTransitionException::between($this, $target);
        }
    }
}
