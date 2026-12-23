<?php

declare(strict_types=1);

namespace Gnango\Marketing\Infrastructure;

use Gnango\Marketing\Application\ProductRepository;
use Gnango\Marketing\Domain\ProductRef;

final class InMemoryProductRepository implements ProductRepository
{
    /** @var array<string, ProductRef> */
    private array $products = [];

    public function get(string $shopId, string $productId): ?ProductRef
    {
        $p = $this->products[$productId] ?? null;

        return $p !== null && $p->shopId === $shopId ? $p : null;
    }

    public function byVariant(string $shopId, string $variantId): ?ProductRef
    {
        foreach ($this->products as $p) {
            if ($p->shopId === $shopId && isset($p->variants[$variantId])) {
                return $p;
            }
        }

        return null;
    }

    public function active(string $shopId, int $limit): array
    {
        $found = array_values(array_filter($this->products, static fn (ProductRef $p): bool => $p->shopId === $shopId && $p->active));
        usort($found, static fn (ProductRef $a, ProductRef $b): int => [$a->name, $a->productId] <=> [$b->name, $b->productId]);

        return array_slice($found, 0, $limit);
    }

    public function save(ProductRef $product): void
    {
        $this->products[$product->productId] = $product;
    }
}
