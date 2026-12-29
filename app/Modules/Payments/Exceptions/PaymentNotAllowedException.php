<?php

declare(strict_types=1);

namespace App\Modules\Payments\Exceptions;

use RuntimeException;

final class PaymentNotAllowedException extends RuntimeException
{
    public static function orderNotPending(int $orderId, string $status): self
    {
        return new self("Order #{$orderId} cannot start a payment while in [{$status}] status.");
    }

    public static function zeroTotalOrder(int $orderId): self
    {
        return new self("Order #{$orderId} has a zero total and does not require payment.");
    }

    public static function orderExpired(int $orderId): self
    {
        return new self("Order #{$orderId} hold has expired and cannot start a payment.");
    }
}
