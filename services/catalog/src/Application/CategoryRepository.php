<?php

declare(strict_types=1);

namespace Gnango\Catalog\Application;

use Gnango\Catalog\Domain\Category;

interface CategoryRepository
{
    public function add(Category $category): void;

    public function update(Category $category): void;

    public function get(string $shopId, string $id): ?Category;

    /** @return list<Category> */
    public function all(string $shopId): array;
}
