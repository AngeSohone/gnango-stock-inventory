<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

/** VAT rates are kept in basis points (18 % = 1800) and shown the way the Python service shows its decimals ("18.00", "0"). */
final class Rate
{
    public static function format(int $bp): string
    {
        return $bp === 0 ? '0' : sprintf('%d.%02d', intdiv($bp, 100), $bp % 100);
    }

    public static function parse(mixed $value): int
    {
        return is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)) ? max(0, min(10000, (int) round((float) $value * 100))) : 0;
    }

    /** The VAT inside a tax-inclusive amount (prices are shown with VAT): amount x rate / (100 + rate), half up. */
    public static function vatIncluded(int $amount, int $bp): int
    {
        if ($bp <= 0 || $amount <= 0) {
            return 0;
        }
        $divisor = 10000 + $bp;

        return intdiv(2 * $amount * $bp + $divisor, 2 * $divisor);
    }
}
