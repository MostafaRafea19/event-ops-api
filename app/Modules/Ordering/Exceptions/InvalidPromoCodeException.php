<?php

declare(strict_types=1);

namespace App\Modules\Ordering\Exceptions;

final class InvalidPromoCodeException extends OrderingException
{
    public static function forCode(string $code): self
    {
        return new self("Promo code [{$code}] is invalid, inactive, or outside its valid window.");
    }
}
