<?php

declare(strict_types=1);

namespace Gnango\Sales\Interfaces\Api;

use Gnango\Kernel\Error\InvalidValue;

/** Days (YYYY-MM-DD) read from a request, at midnight UTC. */
final class Dates
{
    public static function day(string $value, string $field): \DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new InvalidValue("{$field} is a day like 2026-12-31", $field);
        }

        return $date;
    }

    public static function optional(string $value, string $field): ?\DateTimeImmutable
    {
        return $value === '' ? null : self::day($value, $field);
    }
}
