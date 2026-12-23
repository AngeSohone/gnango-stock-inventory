<?php

declare(strict_types=1);

namespace Gnango\Marketing\Infrastructure;

use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;

/** Small conversions shared by the PostgreSQL repositories. */
final class Rows
{
    public static function money(mixed $amount, mixed $currency): ?Money
    {
        return $amount === null || $currency === null ? null : new Money((int) $amount, Currency::from(trim((string) $currency)));
    }

    public static function time(mixed $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable((string) $value);
    }

    public static function optionalTime(mixed $value): ?\DateTimeImmutable
    {
        return $value === null ? null : self::time($value);
    }

    public static function stamp(?\DateTimeImmutable $time): ?string
    {
        return $time?->format('Y-m-d H:i:s.uP');
    }

    public static function string(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }

    public static function bool(mixed $value): bool
    {
        return $value === true || $value === 't' || $value === '1' || $value === 1 || $value === 'true';
    }

    /** @return list<array<string, mixed>> */
    public static function lines(mixed $json): array
    {
        $decoded = json_decode((string) $json, true, 512, \JSON_THROW_ON_ERROR);

        return is_array($decoded) ? array_values($decoded) : [];
    }

    /** @return list<string> */
    public static function strings(mixed $json): array
    {
        $decoded = json_decode((string) $json, true, 512, \JSON_THROW_ON_ERROR);

        return is_array($decoded) ? array_values(array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $decoded)) : [];
    }

    /** @param array<mixed>|object $data */
    public static function json(array|object $data): string
    {
        return json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
    }
}
