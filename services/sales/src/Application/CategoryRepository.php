<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Sales\Domain\CategoryRef;

interface CategoryRepository
{
    public function get(string $shopId, string $categoryId): ?CategoryRef;

    public function upsert(CategoryRef $category): void;

    /** @return list<CategoryRef> */
    public function forShop(string $shopId): array;
}
