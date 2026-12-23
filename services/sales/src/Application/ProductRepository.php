<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Sales\Domain\ProductRef;

/** The products the payment pages sell, from catalog events. */
interface ProductRepository
{
    public function get(string $shopId, string $productId, bool $lock = false): ?ProductRef;

    public function byVariant(string $shopId, string $variantId): ?ProductRef;

    public function upsert(ProductRef $product): void;

    /** @return list<ProductRef> active, published products with at least one variant, by name */
    public function onSale(string $shopId, int $limit): array;
}
