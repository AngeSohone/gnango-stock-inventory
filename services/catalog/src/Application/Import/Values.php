<?php

declare(strict_types=1);

namespace Gnango\Catalog\Application\Import;

use Gnango\Catalog\Domain\CatalogError;
use Gnango\Catalog\Domain\Unit;
use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;

/** Turns what people type in a spreadsheet ("1 250,50 €", "oui", "Kilo") into values. */
final class Values
{
    private const UNITS = ['piece' => Unit::PIECE, 'pieces' => Unit::PIECE, 'pc' => Unit::PIECE, 'unite' => Unit::PIECE, 'kg' => Unit::KG, 'kilo' => Unit::KG, 'l' => Unit::LITRE, 'litre' => Unit::LITRE, 'm' => Unit::METRE, 'metre' => Unit::METRE, 'pack' => Unit::PACK, 'lot' => Unit::PACK];

    /** @return string a plain decimal ("1234.50") */
    public static function decimal(string $text): string
    {
        $cleaned = (string) preg_replace('/[\s\x{00a0}\x{202f}]/u', '', $text);
        $cleaned = (string) preg_replace('/[A-Za-z€$]+$/u', '', $cleaned);
        if (str_contains($cleaned, ',') && str_contains($cleaned, '.')) { // 1.234,50 or 1,234.50: the last separator is the decimal one
            $last = max((int) strrpos($cleaned, ','), (int) strrpos($cleaned, '.'));
            $cleaned = str_replace([',', '.'], '', substr($cleaned, 0, $last)).'.'.substr($cleaned, $last + 1);
        } else {
            $cleaned = str_replace(',', '.', $cleaned);
        }
        if (preg_match('/^-?\d+(\.\d+)?$/', $cleaned) !== 1) {
            throw new CatalogError("'{$text}' is not a number", 'INVALID_NUMBER');
        }

        return $cleaned;
    }

    /** The smallest unit of the currency, rounded half up: "12,5" EUR is 1250, "15000" XOF is 15000. */
    public static function money(string $text, Currency $currency): Money
    {
        $decimal = self::decimal($text);
        $negative = str_starts_with($decimal, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($decimal, '-'), 2), 2, '');
        $exponent = $currency->exponent();
        $digits = str_pad($fraction, $exponent + 1, '0');
        $minor = (int) ($whole.substr($digits, 0, $exponent));
        if ((int) $digits[$exponent] >= 5) {
            ++$minor;
        }
        if ($negative && $minor > 0) {
            throw new CatalogError('an amount cannot be negative', 'NEGATIVE_AMOUNT');
        }

        return Money::of($minor, $currency->value);
    }

    public static function wholeNumber(string $text, string $code, string $message): int
    {
        $decimal = self::decimal($text);
        if (preg_match('/^\d+(\.0+)?$/', $decimal) !== 1) {
            throw new CatalogError($message, $code);
        }

        return (int) $decimal;
    }

    public static function bool(string $text, bool $default = true): bool
    {
        if ($text === '') {
            return $default;
        }
        $value = Fields::fold($text);
        if (in_array($value, ['oui', 'o', 'yes', 'y', 'true', '1', 'actif', 'active', 'x'], true)) {
            return true;
        }
        if (in_array($value, ['non', 'n', 'no', 'false', '0', 'inactif', 'inactive'], true)) {
            return false;
        }
        throw new CatalogError("'{$text}': answer oui or non", 'INVALID_BOOLEAN');
    }

    public static function unit(string $text): Unit
    {
        return self::UNITS[Fields::fold($text)] ?? throw new CatalogError("unknown unit '{$text}' (piece, kg, l, m or pack)", 'INVALID_UNIT');
    }

    /**
     * @param array<string, string> $row
     *
     * @return array<string, string>
     */
    public static function attributes(array $row): array
    {
        $found = [];
        foreach (['taille', 'couleur'] as $key) {
            if (($row[$key] ?? '') !== '') {
                $found[$key] = $row[$key];
            }
        }
        foreach (explode(';', $row['autres_attributs'] ?? '') as $pair) {
            if (trim($pair) === '') {
                continue;
            }
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            if (!str_contains($pair, '=') || trim($key) === '' || trim($value) === '') {
                throw new CatalogError("attribute '{$pair}': write name=value", 'INVALID_ATTRIBUTE');
            }
            $found[trim($key)] = trim($value);
        }

        return $found;
    }
}
