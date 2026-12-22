<?php

declare(strict_types=1);

namespace Gnango\Catalog\Domain;

/** Free text typed by a person: spaces collapsed, empty means none. */
final class Text
{
    public static function clean(?string $value, string $field, int $max, bool $required = false): ?string
    {
        $cleaned = trim((string) preg_replace('/\s+/u', ' ', (string) $value));
        if ($cleaned === '') {
            if ($required) {
                throw new CatalogError("{$field} is required", 'REQUIRED', $field);
            }

            return null;
        }
        if (mb_strlen($cleaned) > $max) {
            throw new CatalogError("{$field} must be at most {$max} characters", 'TOO_LONG', $field);
        }

        return $cleaned;
    }
}
