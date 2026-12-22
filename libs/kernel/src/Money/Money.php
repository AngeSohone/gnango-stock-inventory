<?php

declare(strict_types=1);

namespace Gnango\Kernel\Money;

use Gnango\Kernel\Error\InvalidValue;

final readonly class Money
{
    public function __construct(public int $amount, public Currency $currency)
    {
        if ($amount < 0) {
            throw new InvalidValue('an amount cannot be negative', 'amount');
        }
    }

    public static function of(int $amount, string $currency): self
    {
        $parsed = Currency::tryFrom($currency);
        if ($parsed === null) {
            throw new InvalidValue("unsupported currency {$currency}", 'currency');
        }

        return new self($amount, $parsed);
    }

    public function plus(self $other): self
    {
        $this->sameCurrency($other);

        return new self($this->amount + $other->amount, $this->currency);
    }

    public function times(int $quantity): self
    {
        if ($quantity < 0) {
            throw new InvalidValue('a quantity cannot be negative', 'quantity');
        }

        return new self($this->amount * $quantity, $this->currency);
    }

    private function sameCurrency(self $other): void
    {
        if ($other->currency !== $this->currency) {
            throw new InvalidValue('currencies differ', 'currency');
        }
    }

    /** @return array{amount: int, currency: string} */
    public function toArray(): array
    {
        return ['amount' => $this->amount, 'currency' => $this->currency->value];
    }
}
