<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Gnango\Sales\Application\ProductRepository;
use Gnango\Sales\Domain\ProductRef;

final class InMemoryProductRepository implements ProductRepository
{
    /** @var array<string, ProductRef> */
    private array $products = [];

    public function get(string $shopId, string $productId, bool $lock = false): ?ProductRef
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

    public function upsert(ProductRef $product): void
    {
        $this->products[$product->productId] = $product;
    }

    public function onSale(string $shopId, int $limit): array
    {
        $found = array_values(array_filter($this->products, static fn (ProductRef $p): bool => $p->shopId === $shopId && $p->active && $p->published && $p->variants !== []));
        usort($found, static fn (ProductRef $a, ProductRef $b): int => [mb_strtolower($a->name), $a->productId] <=> [mb_strtolower($b->name), $b->productId]);

        return array_slice($found, 0, $limit);
    }
}
