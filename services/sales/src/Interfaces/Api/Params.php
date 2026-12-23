<?php

declare(strict_types=1);

namespace Gnango\Sales\Interfaces\Api;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Http\Cursor;
use Gnango\Kernel\Id\Ids;
use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;
use Gnango\Sales\Application\ShopSaleLine;
use Gnango\Sales\Domain\DeliveryAddress;
use Gnango\Sales\Domain\SalesError;
use Symfony\Component\HttpFoundation\Request;

/** Reading request parameters the way every sales route does. */
final class Params
{
    public static function uuid(mixed $value, string $field): string
    {
        if (!is_string($value) || !Ids::isValid($value)) {
            throw new InvalidValue("{$field} must be a UUID", $field);
        }

        return $value;
    }

    public static function optionalUuid(mixed $value, string $field): ?string
    {
        return $value === null || $value === '' ? null : self::uuid($value, $field);
    }

    public static function queryUuid(Request $request, string $field): ?string
    {
        $value = $request->query->get($field);

        return self::optionalUuid(is_string($value) ? $value : null, $field);
    }

    /** @return array{0: ?string, 1: int} the decoded cursor and the page size (1 to 100, default 20) */
    public static function page(Request $request): array
    {
        $cursor = $request->query->get('cursor');
        $limit = $request->query->get('limit', '20');
        if (preg_match('/^\d+$/', $limit) !== 1 || (int) $limit < 1 || (int) $limit > 100) {
            throw new InvalidValue('limit is a number from 1 to 100', 'limit');
        }

        return [Cursor::decode(is_string($cursor) ? $cursor : null), (int) $limit];
    }

    /**
     * @template T
     *
     * @param list<T>                           $items  fetched with the page size
     * @param callable(T): array<string, mixed> $render
     * @param callable(T): string               $idOf
     *
     * @return array{items: list<array<string, mixed>>, next_cursor: ?string}
     */
    public static function paged(array $items, int $limit, callable $render, callable $idOf): array
    {
        $last = $items === [] ? null : $items[array_key_last($items)];

        return ['items' => array_map($render, $items), 'next_cursor' => count($items) === $limit && $last !== null ? Cursor::encode($idOf($last)) : null];
    }

    public static function idempotencyKey(Request $request): string
    {
        $key = trim((string) $request->headers->get('Idempotency-Key', ''));
        if ($key === '' || mb_strlen($key) > 200) {
            throw new SalesError('send an Idempotency-Key header (one fresh value per operation, kept when retrying)', 'IDEMPOTENCY_KEY_REQUIRED', [], 428);
        }

        return $key;
    }

    public static function queryDay(Request $request, string $field): ?\DateTimeImmutable
    {
        $value = $request->query->get($field);

        return is_string($value) ? Dates::optional($value, $field) : null;
    }

    /** @param array<string, mixed> $body */
    public static function money(array $body, string $key): ?Money
    {
        $raw = $body[$key] ?? null;
        if ($raw === null) {
            return null;
        }
        if (!is_array($raw) || !is_int($raw['amount'] ?? null) || $raw['amount'] < 0 || !is_string($raw['currency'] ?? null) || Currency::tryFrom($raw['currency']) === null) {
            throw new InvalidValue("{$key} is {amount, currency}", $key);
        }

        return Money::of($raw['amount'], $raw['currency']);
    }

    /** @param array<string, mixed> $body */
    public static function delivery(array $body, bool $required): ?DeliveryAddress
    {
        $raw = $body['delivery'] ?? null;
        if ($raw === null) {
            return $required ? throw new InvalidValue('delivery is required', 'delivery') : null;
        }
        if (!is_array($raw)) {
            throw new InvalidValue('delivery is {line, city, country?, landmark?}', 'delivery');
        }
        foreach (['line', 'city', 'country', 'landmark'] as $key) {
            if (isset($raw[$key]) && !is_string($raw[$key])) {
                throw new InvalidValue("delivery.{$key} must be text", 'delivery');
            }
        }

        return DeliveryAddress::of((string) ($raw['line'] ?? ''), (string) ($raw['city'] ?? ''), $raw['country'] ?? null, $raw['landmark'] ?? null);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return list<ShopSaleLine>
     */
    public static function saleLines(array $body): array
    {
        $raw = $body['lines'] ?? null;
        if (!is_array($raw) || $raw === [] || count($raw) > 50) {
            throw new InvalidValue('lines holds 1 to 50 lines', 'lines');
        }
        $lines = [];
        foreach ($raw as $line) {
            if (!is_array($line) || !is_int($line['quantity'] ?? null) || $line['quantity'] < 1 || $line['quantity'] > 999) {
                throw new InvalidValue('each line needs a quantity from 1 to 999', 'lines');
            }
            $lines[] = new ShopSaleLine(self::uuid($line['variant_id'] ?? null, 'variant_id'), $line['quantity'], self::money($line, 'unit_price'));
        }

        return $lines;
    }

    /** @param array<string, mixed> $body */
    public static function language(array $body): string
    {
        $language = $body['language'] ?? 'fr';
        if (!in_array($language, ['fr', 'en'], true)) {
            throw new InvalidValue('language is fr or en', 'language');
        }

        return $language;
    }
}
