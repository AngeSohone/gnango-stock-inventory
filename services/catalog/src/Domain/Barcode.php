<?php

declare(strict_types=1);

namespace Gnango\Catalog\Domain;

/** EAN-8, UPC-A, EAN-13 and GTIN-14 are checksum-validated; other (internal) codes are free text. */
final readonly class Barcode
{
    public string $value;

    public function __construct(string $value)
    {
        $code = trim($value);
        if ($code === '' || mb_strlen($code) > 128) {
            throw new CatalogError('barcode must be 1 to 128 characters', 'INVALID_BARCODE', 'barcode');
        }
        if (ctype_digit($code) && in_array(strlen($code), [8, 12, 13, 14], true) && !self::checksumOk($code)) {
            throw new CatalogError("barcode {$code} has an invalid check digit", 'INVALID_BARCODE', 'barcode');
        }
        $this->value = $code;
    }

    private static function checksumOk(string $digits): bool
    {
        $body = substr($digits, 0, -1);
        $check = (int) substr($digits, -1);
        $total = 0;
        foreach (str_split(strrev($body)) as $i => $d) {
            $total += (int) $d * ($i % 2 === 0 ? 3 : 1);
        }

        return (10 - $total % 10) % 10 === $check;
    }
}
