<?php

declare(strict_types=1);

namespace Gnango\Catalog\Application;

use Gnango\Catalog\Domain\Category;
use Gnango\Kernel\Error\AlreadyExists;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Error\VersionConflict;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;

final readonly class Categories
{
    public function __construct(private CategoryRepository $categories, private EventBus $events, private UnitOfWork $unitOfWork)
    {
    }

    public function create(Actor $actor, string $name, ?string $parentId = null, ?string $productType = null): Category
    {
        $actor->require(Permission::CATALOG_WRITE);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($shop, $name, $parentId, $productType): Category {
            $parent = $parentId === null ? null : ($this->categories->get($shop, $parentId) ?? throw new NotFound('parent category not found'));
            $category = Category::create($shop, $name, $parent, $productType);
            foreach ($this->categories->all($shop) as $existing) {
                if (mb_strtolower($existing->name()) === mb_strtolower($category->name()) && $existing->parentId === $category->parentId) {
                    throw new AlreadyExists("category '{$category->name()}' already exists");
                }
            }
            $this->categories->add($category);
            $this->events->publish($category->pullEvents());

            return $category;
        });
    }

    public function rename(Actor $actor, string $id, int $expectedVersion, string $name, ?string $productType = null): Category
    {
        $actor->require(Permission::CATALOG_WRITE);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($shop, $id, $expectedVersion, $name, $productType): Category {
            $category = $this->categories->get($shop, $id) ?? throw new NotFound('category not found');
            if ($category->version() !== $expectedVersion) {
                throw new VersionConflict("the resource was modified (current version {$category->version()})");
            }
            $category->rename($name, $productType);
            $this->categories->update($category);
            $this->events->publish($category->pullEvents());

            return $category;
        });
    }

    /** @return list<Category> top-level first, then by name */
    public function list(Actor $actor): array
    {
        $actor->require(Permission::CATALOG_READ);
        $all = $this->unitOfWork->transactional($actor->shop(), fn (): array => $this->categories->all($actor->shop()));
        usort($all, static fn (Category $a, Category $b): int => [$a->parentId !== null, mb_strtolower($a->name())] <=> [$b->parentId !== null, mb_strtolower($b->name())]);

        return $all;
    }
}
