<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

/** A category of the shop's catalogue (catalog.category.upserted.v1): a name and its parent. */
final readonly class CategoryRef
{
    public function __construct(public string $categoryId, public string $shopId, public string $name, public ?string $parentId = null, public int $version = 0)
    {
    }
}
