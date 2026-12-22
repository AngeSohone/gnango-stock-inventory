<?php

declare(strict_types=1);

namespace Gnango\Kernel\Money;

enum Currency: string
{
    case XOF = 'XOF';
    case EUR = 'EUR';
    case USD = 'USD';

    /** Digits after the decimal point: amounts are always stored as integers of the smallest unit. */
    public function exponent(): int
    {
        return $this === self::XOF ? 0 : 2;
    }
}
