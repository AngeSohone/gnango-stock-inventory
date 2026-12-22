<?php

declare(strict_types=1);

namespace Gnango\Catalog\Application;

use Gnango\Catalog\Domain\Product;

interface ProductRepository
{
    public function add(Product $product): void;

    /** Writes a product that exists, as its new version: `VersionConflict` when someone else saved first. */
    public function update(Product $product): void;

    /** The purchase cost projection changes without a new version of the product: nothing is announced. */
    public function saveCosts(Product $product): void;

    public function get(string $shopId, string $id, bool $lock = false): ?Product;

    public function byVariant(string $shopId, string $variantId): ?Product;

    /** Exact match on a variant's reference (any case), barcode or QR code content. */
    public function byCode(string $shopId, string $code): ?Product;

    /**
     * @param list<string> $skus
     *
     * @return list<string> those already used by another product
     */
    public function takenSkus(string $shopId, array $skus, ?string $excludingProduct = null): array;

    /**
     * @param list<string> $codes
     *
     * @return list<string>
     */
    public function takenQrCodes(string $shopId, array $codes, ?string $excludingProduct = null): array;

    /**
     * Without `$query`: ordered by id, paged with `$after`. With it: full-text search (name, brand, description; prefixes, accents
     * and small typos tolerated) plus reference, barcode and QR matches, best first; `$after` is ignored (ranked results cannot be paged).
     *
     * @return list<Product>
     */
    public function search(string $shopId, ?string $query, ?string $categoryId, ?bool $active, ?string $after, int $limit, ?string $providerId = null): array;
}
