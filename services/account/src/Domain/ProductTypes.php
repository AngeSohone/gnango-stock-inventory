<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Error\InvalidValue;

/** What a shop sells: chosen by the administrator who opens it; the catalogue gets one category per type. */
final class ProductTypes
{
    public const ALL = ['clothing', 'shoes', 'food', 'beauty', 'electronics', 'home', 'other'];

    /**
     * Known types only, without duplicates, in the platform's order.
     *
     * @param list<mixed> $values
     *
     * @return list<string>
     */
    public static function clean(array $values): array
    {
        $wanted = [];
        foreach ($values as $value) {
            $type = is_string($value) ? strtolower(trim($value)) : '';
            if ($type === '') {
                continue;
            }
            if (!in_array($type, self::ALL, true)) {
                throw new InvalidValue("unknown product type: {$type}", 'product_types');
            }
            $wanted[$type] = true;
        }

        return array_values(array_filter(self::ALL, static fn (string $t): bool => isset($wanted[$t])));
    }
}
