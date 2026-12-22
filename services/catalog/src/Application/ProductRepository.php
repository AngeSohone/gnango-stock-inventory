<?php

declare(strict_types=1);

namespace Gnango\Catalog\Application;

use Gnango\Catalog\Domain\Product;

/** Every method is scoped to one shop: a product of another shop simply does not exist. */
interface ProductRepository
{
    public function add(Product $product): void;

    public function get(string $shopId, string $id): ?Product;

    /** @return list<Product> */
    public function list(string $shopId, int $limit): array;

    public function skuTaken(string $shopId, string $sku): bool;
}
