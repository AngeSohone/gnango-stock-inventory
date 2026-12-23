<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

/** Customer phone numbers: the customer book's key, stored in E.164 (`+2250701020304`). */
final class Phone
{
    /**
     * `07 01 02 03 04` in a Côte d'Ivoire shop -> `+2250701020304`; numbers starting with `+` or `00` keep their own country.
     *
     * @throws SalesError INVALID_PHONE
     */
    public static function normalise(string $raw, ?string $country): string
    {
        $text = trim($raw);
        if (str_starts_with($text, '00')) {
            $text = '+'.substr($text, 2);
        }
        $util = PhoneNumberUtil::getInstance();
        try {
            $number = $util->parse($text, str_starts_with($text, '+') ? null : ($country === null || $country === '' ? 'CI' : strtoupper($country)));
        } catch (NumberParseException) {
            throw new SalesError('enter a valid phone number', 'INVALID_PHONE', ['value' => mb_substr($raw, 0, 40)]);
        }
        if (!$util->isValidNumber($number)) {
            throw new SalesError('enter a valid phone number', 'INVALID_PHONE', ['value' => mb_substr($raw, 0, 40)]);
        }

        return $util->format($number, PhoneNumberFormat::E164);
    }

    /** For public pages (receipts): `+225 •• •• 03 04`. */
    public static function mask(string $e164): string
    {
        if (mb_strlen($e164) < 8) {
            return $e164;
        }

        return mb_substr($e164, 0, 4).' •• •• '.mb_substr($e164, -4, 2).' '.mb_substr($e164, -2);
    }
}
