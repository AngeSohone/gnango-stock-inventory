<?php

declare(strict_types=1);

namespace Gnango\Catalog\Domain;

use Gnango\Kernel\Event\DomainEvent;
use Gnango\Kernel\Event\Versioned;

/** A category was created or renamed: consumers that show categories keep their names. */
final readonly class CategoryUpserted implements DomainEvent, Versioned
{
    public function __construct(public string $categoryId, public string $shopId, public int $version, public string $name, public ?string $parentId)
    {
    }

    public function type(): string
    {
        return 'catalog.category.upserted.v1';
    }

    public function subject(): string
    {
        return $this->categoryId;
    }

    public function shopId(): string
    {
        return $this->shopId;
    }

    public function aggregateVersion(): int
    {
        return $this->version;
    }

    public function data(): array
    {
        return ['category_id' => $this->categoryId, 'shop_id' => $this->shopId, 'name' => $this->name, 'parent_id' => $this->parentId];
    }
}
