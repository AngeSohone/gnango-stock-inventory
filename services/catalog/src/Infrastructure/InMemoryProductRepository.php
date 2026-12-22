<?php

declare(strict_types=1);

namespace Gnango\Catalog\Infrastructure;

use Gnango\Catalog\Application\ProductRepository;
use Gnango\Catalog\Domain\Product;

/** Dev and tests. The Doctrine repository (PostgreSQL, row-level security) replaces it. */
final class InMemoryProductRepository implements ProductRepository
{
    /** @var array<string, Product> */
    private array $products = [];

    public function add(Product $product): void
    {
        $this->products[$product->id] = $product;
    }

    public function get(string $shopId, string $id): ?Product
    {
        $product = $this->products[$id] ?? null;

        return $product !== null && $product->shopId === $shopId ? $product : null;
    }

    public function list(string $shopId, int $limit): array
    {
        $mine = array_values(array_filter($this->products, static fn (Product $p): bool => $p->shopId === $shopId));
        usort($mine, static fn (Product $a, Product $b): int => $b->id <=> $a->id); // v7 ids: newest first

        return array_slice($mine, 0, $limit);
    }

    public function skuTaken(string $shopId, string $sku): bool
    {
        foreach ($this->products as $product) {
            if ($product->shopId === $shopId && in_array($sku, $product->skus(), true)) {
                return true;
            }
        }

        return false;
    }
}
