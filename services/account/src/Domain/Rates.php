<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Error\InvalidValue;

/** A VAT rate is kept in basis points (20 % = 2000) and shown with two decimals ("20.00"). */
final class Rates
{
    public static function format(int $bp): string
    {
        return sprintf('%d.%02d', intdiv($bp, 100), $bp % 100);
    }

    public static function parse(mixed $value): int
    {
        if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
            throw new InvalidValue('the tax rate is a number between 0 and 100', 'tax_rate');
        }
        $rate = (float) $value;
        if ($rate < 0 || $rate > 100) {
            throw new InvalidValue('the tax rate is a number between 0 and 100', 'tax_rate');
        }

        return (int) round($rate * 100);
    }
}
