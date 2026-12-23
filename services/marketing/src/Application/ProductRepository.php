<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

use Gnango\Marketing\Domain\ProductRef;

interface ProductRepository
{
    public function get(string $shopId, string $productId): ?ProductRef;

    public function byVariant(string $shopId, string $variantId): ?ProductRef;

    /** @return list<ProductRef> the shop's active products, by name */
    public function active(string $shopId, int $limit): array;

    public function save(ProductRef $product): void;
}
