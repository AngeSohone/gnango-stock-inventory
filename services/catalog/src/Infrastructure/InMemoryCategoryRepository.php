<?php

declare(strict_types=1);

namespace Gnango\Catalog\Infrastructure;

use Gnango\Catalog\Application\CategoryRepository;
use Gnango\Catalog\Domain\Category;

final class InMemoryCategoryRepository implements CategoryRepository
{
    /** @var array<string, Category> */
    private array $categories = [];

    public function add(Category $category): void
    {
        $this->categories[$category->id] = $category;
    }

    public function update(Category $category): void
    {
        $this->categories[$category->id] = $category;
    }

    public function get(string $shopId, string $id): ?Category
    {
        $category = $this->categories[$id] ?? null;

        return $category !== null && $category->shopId === $shopId ? $category : null;
    }

    public function all(string $shopId): array
    {
        return array_values(array_filter($this->categories, static fn (Category $c): bool => $c->shopId === $shopId));
    }
}
