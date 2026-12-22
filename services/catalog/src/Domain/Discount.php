<?php

declare(strict_types=1);

namespace Gnango\Catalog\Domain;

/**
 * A sale on a product: a percentage (1-90), a name shown to customers, and an optional start and end. Outside its dates the
 * discount simply does not apply: there is nothing to switch on or off.
 */
final class Discount
{
    /**
     * @param array<string, mixed> $raw
     *
     * @return array{percent: int, label: ?string, starts_at: ?string, ends_at: ?string}
     */
    public static function check(array $raw): array
    {
        $percent = $raw['percent'] ?? null;
        if (is_string($percent) && ctype_digit($percent)) {
            $percent = (int) $percent;
        }
        if (!is_int($percent)) {
            throw new CatalogError('give the discount in percent', 'INVALID_DISCOUNT', 'discount');
        }
        if ($percent < 1 || $percent > 90) {
            throw new CatalogError('a discount is between 1 and 90 %', 'INVALID_DISCOUNT', 'discount');
        }
        $label = is_string($raw['label'] ?? null) ? Text::clean($raw['label'], 'label', 40) : null;
        $dates = [];
        foreach (['starts_at', 'ends_at'] as $key) {
            $value = $raw[$key] ?? null;
            if ($value === null || $value === '') {
                $dates[$key] = null;
                continue;
            }
            try {
                $parsed = new \DateTimeImmutable(is_string($value) ? $value : throw new \InvalidArgumentException(), new \DateTimeZone('UTC'));
            } catch (\Exception) {
                throw new CatalogError("{$key} is not a date", 'INVALID_DISCOUNT', 'discount');
            }
            $dates[$key] = $parsed->format(\DATE_ATOM);
        }
        if ($dates['starts_at'] !== null && $dates['ends_at'] !== null && strtotime($dates['ends_at']) <= strtotime($dates['starts_at'])) {
            throw new CatalogError('the sale must end after it starts', 'INVALID_DISCOUNT', 'discount');
        }

        return ['percent' => $percent, 'label' => $label, 'starts_at' => $dates['starts_at'], 'ends_at' => $dates['ends_at']];
    }
}
