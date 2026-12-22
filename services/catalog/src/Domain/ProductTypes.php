<?php

declare(strict_types=1);

namespace Gnango\Catalog\Domain;

/** What a shop sells: the shop's categories are named after it. */
final class ProductTypes
{
    public const ALL = ['clothing', 'shoes', 'food', 'beauty', 'electronics', 'home', 'other'];
    private const NAMES = [
        'fr' => ['clothing' => 'Vêtements', 'shoes' => 'Chaussures', 'food' => 'Alimentaire', 'beauty' => 'Beauté et soins', 'electronics' => 'Électronique', 'home' => 'Maison et déco', 'other' => 'Autres'],
        'en' => ['clothing' => 'Clothing', 'shoes' => 'Shoes', 'food' => 'Food', 'beauty' => 'Beauty and care', 'electronics' => 'Electronics', 'home' => 'Home and decor', 'other' => 'Other'],
    ];

    public static function categoryName(string $type, string $language): string
    {
        return (self::NAMES[$language] ?? self::NAMES['fr'])[$type] ?? $type;
    }

    public static function check(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        $type = strtolower(trim($value));
        if (!in_array($type, self::ALL, true)) {
            throw new CatalogError("unknown product type: {$type}", 'INVALID_PRODUCT_TYPE', 'product_type');
        }

        return $type;
    }
}
