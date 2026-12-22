<?php

declare(strict_types=1);

namespace Gnango\Catalog\Domain;

/** Shop-unique reference ("Référence" in the UI), stored upper-case. */
final readonly class Sku
{
    public string $value;

    public function __construct(string $value)
    {
        $normalised = strtoupper(trim($value));
        if (preg_match('/^[A-Z0-9][A-Z0-9._\/-]{0,63}$/', $normalised) !== 1) {
            throw new CatalogError('invalid reference: 1 to 64 letters, digits, . _ / -', 'INVALID_SKU', 'sku');
        }
        $this->value = $normalised;
    }

    public static function generate(string $name): self
    {
        $ascii = strtoupper((string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name));
        $prefix = substr((string) preg_replace('/[^A-Z0-9]/', '', $ascii), 0, 4);
        $prefix = $prefix === '' ? 'PRD' : $prefix;
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $suffix = '';
        for ($i = 0; $i < 5; ++$i) {
            $suffix .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return new self($prefix.'-'.$suffix);
    }
}
