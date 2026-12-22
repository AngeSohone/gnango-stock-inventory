<?php

declare(strict_types=1);

namespace Gnango\Catalog\Infrastructure;

use Gnango\Catalog\Application\ProductRepository;
use Gnango\Catalog\Domain\Product;
use Gnango\Kernel\Error\VersionConflict;

/** Dev and tests. The Doctrine repository (PostgreSQL, row-level security) replaces it. */
final class InMemoryProductRepository implements ProductRepository
{
    /** @var array<string, Product> */
    private array $products = [];
    /** @var array<string, int> */
    private array $versions = [];

    public function add(Product $product): void
    {
        $this->products[$product->id] = $product;
        $this->versions[$product->id] = $product->version();
    }

    public function update(Product $product): void
    {
        if (($this->versions[$product->id] ?? null) !== $product->version() - 1) {
            throw new VersionConflict('the resource was modified by someone else');
        }
        $this->products[$product->id] = $product;
        $this->versions[$product->id] = $product->version();
    }

    public function saveCosts(Product $product): void
    {
        $this->products[$product->id] = $product;
    }

    public function get(string $shopId, string $id, bool $lock = false): ?Product
    {
        $product = $this->products[$id] ?? null;

        return $product !== null && $product->shopId === $shopId ? $product : null;
    }

    public function byVariant(string $shopId, string $variantId): ?Product
    {
        foreach ($this->mine($shopId) as $product) {
            foreach ($product->variants() as $variant) {
                if ($variant->id === $variantId) {
                    return $product;
                }
            }
        }

        return null;
    }

    public function byCode(string $shopId, string $code): ?Product
    {
        foreach ($this->mine($shopId) as $product) {
            foreach ($product->variants() as $variant) {
                if ($variant->sku->value === strtoupper($code) || $variant->barcode?->value === $code || $variant->qrCode?->value === $code) {
                    return $product;
                }
            }
        }

        return null;
    }

    public function takenSkus(string $shopId, array $skus, ?string $excludingProduct = null): array
    {
        return $this->taken($shopId, $skus, $excludingProduct, static fn (Product $p): array => $p->skus());
    }

    public function takenQrCodes(string $shopId, array $codes, ?string $excludingProduct = null): array
    {
        return $this->taken($shopId, $codes, $excludingProduct, static fn (Product $p): array => $p->qrCodes());
    }

    public function search(string $shopId, ?string $query, ?string $categoryId, ?bool $active, ?string $after, int $limit, ?string $providerId = null): array
    {
        $found = array_values(array_filter($this->mine($shopId), static fn (Product $p): bool => ($active === null || $p->active() === $active)
            && ($categoryId === null || $p->categoryId() === $categoryId)
            && ($providerId === null || $p->providerId() === $providerId)));
        $term = mb_strtolower(trim((string) $query));
        if ($term !== '') {
            $found = array_values(array_filter($found, static function (Product $p) use ($term): bool {
                if (str_contains(mb_strtolower($p->name().' '.$p->brand().' '.$p->description()), $term)) {
                    return true;
                }
                foreach ($p->variants() as $v) {
                    if (str_starts_with($v->sku->value, strtoupper($term)) || $v->barcode?->value === $term || $v->qrCode?->value === $term) {
                        return true;
                    }
                }

                return false;
            }));
        } elseif ($after !== null) {
            $found = array_values(array_filter($found, static fn (Product $p): bool => $p->id > $after));
        }

        return array_slice($found, 0, $limit);
    }

    /** @return list<Product> by id, like the database */
    private function mine(string $shopId): array
    {
        $mine = array_values(array_filter($this->products, static fn (Product $p): bool => $p->shopId === $shopId));
        usort($mine, static fn (Product $a, Product $b): int => $a->id <=> $b->id);

        return $mine;
    }

    /**
     * @param list<string>                    $values
     * @param callable(Product): list<string> $of
     *
     * @return list<string>
     */
    private function taken(string $shopId, array $values, ?string $excluding, callable $of): array
    {
        $taken = [];
        foreach ($this->mine($shopId) as $product) {
            if ($product->id !== $excluding) {
                $taken = [...$taken, ...array_intersect($of($product), $values)];
            }
        }

        return array_values(array_unique($taken));
    }
}
