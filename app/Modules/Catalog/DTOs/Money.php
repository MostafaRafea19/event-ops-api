<?php

declare(strict_types=1);

namespace App\Modules\Catalog\DTOs;

use InvalidArgumentException;

final readonly class Money
{
    public string $currency;

    public function __construct(
        public int $amountMinor,
        string $currency,
    ) {
        if ($amountMinor < 0) {
            throw new InvalidArgumentException('Money amount in minor units cannot be negative.');
        }

        $normalized = strtoupper(trim($currency));
        if (! preg_match('/^[A-Z]{3}$/', $normalized)) {
            throw new InvalidArgumentException('Currency must be a 3-letter ISO 4217 code.');
        }

        $this->currency = $normalized;
    }

    public function multiply(int $quantity): self
    {
        if ($quantity < 0) {
            throw new InvalidArgumentException('Quantity cannot be negative.');
        }

        return new self($this->amountMinor * $quantity, $this->currency);
    }

    public function add(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->amountMinor + $other->amountMinor, $this->currency);
    }

    public function subtract(self $other): self
    {
        $this->assertSameCurrency($other);

        if ($other->amountMinor > $this->amountMinor) {
            throw new InvalidArgumentException('Money subtraction cannot result in a negative amount.');
        }

        return new self($this->amountMinor - $other->amountMinor, $this->currency);
    }

    /**
     * Pure integer half-up percentage calculation: round(amount * percent / 100) without floats.
     */
    public function percentageHalfUp(int $percent): self
    {
        if ($percent < 0 || $percent > 100) {
            throw new InvalidArgumentException('Percentage must be between 0 and 100.');
        }

        $discount = intdiv(($this->amountMinor * $percent) + 50, 100);

        return new self($discount, $this->currency);
    }

    private function assertSameCurrency(self $other): void
    {
        if ($this->currency !== $other->currency) {
            throw new InvalidArgumentException("Currency mismatch: {$this->currency} vs {$other->currency}.");
        }
    }
}
