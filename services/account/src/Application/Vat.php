<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

final class Vat
{
    /**
     * The VAT and the net of an amount that includes VAT, in minor units; the VAT rounds half to even, as accountants do.
     *
     * @return array{0: int, 1: int}
     */
    public static function split(int $gross, int $rateBp): array
    {
        if ($rateBp <= 0) {
            return [0, $gross];
        }
        $divisor = 10000 + $rateBp;
        $vat = intdiv($gross * $rateBp, $divisor);
        $twice = 2 * (($gross * $rateBp) % $divisor);
        if ($twice > $divisor || ($twice === $divisor && $vat % 2 === 1)) {
            ++$vat;
        }

        return [$vat, $gross - $vat];
    }
}
