<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Gnango\Sales\Application\CategoryRepository;
use Gnango\Sales\Domain\CategoryRef;

final class InMemoryCategoryRepository implements CategoryRepository
{
    /** @var array<string, CategoryRef> */
    private array $categories = [];

    public function get(string $shopId, string $categoryId): ?CategoryRef
    {
        $c = $this->categories[$categoryId] ?? null;

        return $c !== null && $c->shopId === $shopId ? $c : null;
    }

    public function upsert(CategoryRef $category): void
    {
        $this->categories[$category->categoryId] = $category;
    }

    public function forShop(string $shopId): array
    {
        return array_values(array_filter($this->categories, static fn (CategoryRef $c): bool => $c->shopId === $shopId));
    }
}
