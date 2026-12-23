<?php

declare(strict_types=1);

namespace Gnango\Marketing\Domain;

/** Projection of a catalog product: what a post shows (name, description, brand, images, prices). */
final class ProductRef
{
    /**
     * @param list<string>               $images
     * @param array<string, VariantInfo> $variants
     */
    public function __construct(
        public readonly string $productId,
        public readonly string $shopId,
        public string $name,
        public ?string $description = null,
        public ?string $brand = null,
        public array $images = [],
        public bool $active = true,
        public array $variants = [],
        public int $version = 0, // the catalog product's version this projection reflects
    ) {
    }

    public function title(string $variantId): string
    {
        $variant = $this->variants[$variantId] ?? null;
        $attrs = $variant === null ? '' : ($variant->name ?? implode(' ', $variant->attributes));

        return trim("{$this->name} {$attrs}");
    }
}
