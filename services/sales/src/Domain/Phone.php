<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Error\InvalidValue;

/** A phone number in the international format (E.164): the key of a customer. */
final class Phone
{
    public static function e164(string $raw, string $field = 'phone'): string
    {
        $phone = (string) preg_replace('/[\s.\-()]/', '', $raw);
        if (str_starts_with($phone, '00')) {
            $phone = '+'.substr($phone, 2);
        }
        if (preg_match('/^\+[1-9][0-9]{6,14}$/', $phone) !== 1) {
            throw new InvalidValue('give the phone number with its country code, like +221 77 000 00 00', $field);
        }

        return $phone;
    }
}
