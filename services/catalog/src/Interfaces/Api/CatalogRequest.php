<?php

declare(strict_types=1);

namespace Gnango\Catalog\Interfaces\Api;

use Gnango\Catalog\Domain\VariantSpec;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Http\JsonBody;
use Gnango\Kernel\Money\Money;

/** Reads the JSON shapes of the catalog API into domain values. */
final class CatalogRequest
{
    private const DETAILS = ['category_id', 'provider_id', 'brand', 'description', 'unit', 'discount', 'tax_rate', 'images', 'video', 'active'];

    /** @param array<string, mixed> $body */
    public static function variant(array $body): VariantSpec
    {
        $raw = $body['prices'] ?? null;
        if (!is_array($raw) || !array_is_list($raw) || $raw === []) {
            throw new InvalidValue('prices must be a non-empty list of {amount, currency}', 'prices');
        }
        $prices = [];
        foreach ($raw as $price) {
            if (!is_array($price) || !is_int($price['amount'] ?? null) || !is_string($price['currency'] ?? null)) {
                throw new InvalidValue('a price is {amount (integer), currency}', 'prices');
            }
            $prices[] = Money::of($price['amount'], $price['currency']);
        }
        $attributes = $body['attributes'] ?? [];
        if (!is_array($attributes) || ($attributes !== [] && array_is_list($attributes))) {
            throw new InvalidValue('attributes is an object of text values', 'attributes');
        }

        return new VariantSpec(
            $prices,
            JsonBody::optionalString($body, 'sku', 64),
            JsonBody::optionalString($body, 'barcode', 32),
            array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : throw new InvalidValue('attributes are text', 'attributes'), $attributes),
            JsonBody::optionalInt($body, 'min_stock') ?? 0,
            !array_key_exists('active', $body) || (bool) $body['active'],
            JsonBody::optionalString($body, 'qr_code', 64),
            JsonBody::optionalString($body, 'title', 120),
        );
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return list<VariantSpec>
     */
    public static function variants(array $body): array
    {
        $raw = $body['variants'] ?? null;
        if (!is_array($raw) || !array_is_list($raw) || $raw === []) {
            throw new InvalidValue('variants must be a non-empty list', 'variants');
        }

        return array_map(static fn (mixed $v): VariantSpec => is_array($v) ? self::variant($v) : throw new InvalidValue('a variant is an object', 'variants'), $raw);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed> the product details present in the body
     */
    public static function details(array $body, bool $withName = false): array
    {
        $out = [];
        foreach ([...self::DETAILS, ...($withName ? ['name'] : [])] as $key) {
            if (array_key_exists($key, $body)) {
                $out[$key] = $body[$key];
            }
        }

        return $out;
    }
}
