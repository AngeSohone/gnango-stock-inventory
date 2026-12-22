<?php

declare(strict_types=1);

namespace Gnango\Inventory\Interfaces\Api;

use Gnango\Inventory\Domain\InventoryError;
use Gnango\Inventory\Domain\SupplyLineSpec;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Http\Cursor;
use Gnango\Kernel\Http\IfMatch;
use Gnango\Kernel\Id\Ids;
use Gnango\Kernel\Money\Money;
use Symfony\Component\HttpFoundation\Request;

/** Reading request parameters the way every inventory route does. */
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

    /** A query string value that must be a UUID when present. */
    public static function queryUuid(Request $request, string $field): ?string
    {
        $value = $request->query->get($field);

        return self::optionalUuid(is_string($value) ? $value : null, $field);
    }

    /**
     * A query parameter repeated (`?variant_id=a&variant_id=b`, how API clients send lists); `name[]=` works too.
     *
     * @return list<string>
     */
    public static function queryList(Request $request, string $name): array
    {
        $values = [];
        foreach (explode('&', (string) $request->server->get('QUERY_STRING', $request->getQueryString())) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            if (urldecode($key) === $name || urldecode($key) === $name.'[]') {
                $values[] = urldecode($value);
            }
        }

        return $values;
    }

    /** @return array{0: ?string, 1: int} the decoded cursor and the page size (1 to 200) */
    public static function page(Request $request, int $default = 50): array
    {
        $cursor = $request->query->get('cursor');

        return [Cursor::decode(is_string($cursor) ? $cursor : null), max(1, min($request->query->getInt('limit', $default), 200))];
    }

    /**
     * @template T of object
     *
     * @param list<T>                           $items  fetched with one more than the page size
     * @param callable(T): array<string, mixed> $render
     * @param callable(T): string               $idOf
     *
     * @return array{items: list<array<string, mixed>>, next_cursor: ?string}
     */
    public static function paged(array $items, int $limit, callable $render, callable $idOf): array
    {
        $more = count($items) > $limit;
        $items = array_slice($items, 0, $limit);
        $last = $items === [] ? null : $items[array_key_last($items)];

        return ['items' => array_map($render, $items), 'next_cursor' => $more && $last !== null ? Cursor::encode($idOf($last)) : null];
    }

    /** `If-Match` when sent, null otherwise. */
    public static function optionalVersion(Request $request): ?int
    {
        return $request->headers->has('If-Match') ? IfMatch::version($request) : null;
    }

    public static function idempotencyKey(Request $request): string
    {
        $key = trim((string) $request->headers->get('Idempotency-Key', ''));
        if ($key === '' || mb_strlen($key) > 200) {
            throw new InventoryError('send an Idempotency-Key header (one fresh value per operation, kept when retrying)', 'IDEMPOTENCY_KEY_REQUIRED');
        }

        return $key;
    }

    /**
     * `lines: [{variant_id, quantity}]` merged per variant.
     *
     * @param array<string, mixed> $body
     *
     * @return array<string, int>
     */
    public static function quantities(array $body, string $key = 'lines', int $max = 500): array
    {
        $lines = $body[$key] ?? null;
        if (!is_array($lines) || $lines === [] || count($lines) > $max) {
            throw new InvalidValue("{$key} must hold 1 to {$max} lines", $key);
        }
        $out = [];
        foreach ($lines as $line) {
            if (!is_array($line) || !is_int($line['quantity'] ?? null) || $line['quantity'] < 1) {
                throw new InvalidValue('each line needs a positive whole quantity', $key);
            }
            $variant = self::uuid($line['variant_id'] ?? null, 'variant_id');
            $out[$variant] = ($out[$variant] ?? 0) + $line['quantity'];
        }

        return $out;
    }

    /** @return list<SupplyLineSpec> */
    public static function supplyLines(mixed $lines, string $currency): array
    {
        if (!is_array($lines) || $lines === [] || count($lines) > 200) {
            throw new InvalidValue('a supply holds 1 to 200 lines', 'lines');
        }
        $specs = [];
        foreach ($lines as $line) {
            if (!is_array($line) || !is_int($line['quantity'] ?? null) || !is_int($line['unit_cost'] ?? null) || $line['unit_cost'] < 0) {
                throw new InvalidValue('a line needs a whole quantity and a unit_cost (smallest currency unit)', 'lines');
            }
            $specs[] = new SupplyLineSpec(self::uuid($line['variant_id'] ?? null, 'variant_id'), $line['quantity'], Money::of($line['unit_cost'], $currency));
        }

        return $specs;
    }

    public static function money(mixed $amount, string $currency, string $field): ?Money
    {
        if ($amount === null) {
            return null;
        }
        if (!is_int($amount) || $amount < 0) {
            throw new InvalidValue("{$field} must be a whole amount, zero or more", $field);
        }

        return Money::of($amount, $currency);
    }
}
