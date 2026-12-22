<?php

declare(strict_types=1);

namespace Gnango\Catalog\Infrastructure;

use Doctrine\DBAL\Connection;
use Gnango\Catalog\Application\CategoryRepository;
use Gnango\Catalog\Domain\Category;
use Gnango\Kernel\Error\VersionConflict;

final readonly class DbalCategoryRepository implements CategoryRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function add(Category $category): void
    {
        $this->connection->insert('categories', ['id' => $category->id, 'shop_id' => $category->shopId, 'name' => $category->name(), 'parent_id' => $category->parentId, 'product_type' => $category->productType(), 'version' => $category->version()]);
    }

    public function update(Category $category): void
    {
        $changed = $this->connection->executeStatement(
            'UPDATE categories SET name = ?, product_type = ?, version = ? WHERE id = ? AND shop_id = ? AND version = ?',
            [$category->name(), $category->productType(), $category->version(), $category->id, $category->shopId, $category->version() - 1],
        );
        if ($changed === 0) {
            throw new VersionConflict('the resource was modified by someone else');
        }
    }

    public function get(string $shopId, string $id): ?Category
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM categories WHERE id = ? AND shop_id = ?', [$id, $shopId]);

        return $row === false ? null : $this->hydrate($row);
    }

    public function all(string $shopId): array
    {
        return array_map($this->hydrate(...), $this->connection->fetchAllAssociative('SELECT * FROM categories WHERE shop_id = ? ORDER BY id', [$shopId]));
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): Category
    {
        return Category::restore((string) $row['id'], (string) $row['shop_id'], (string) $row['name'], $row['parent_id'] === null ? null : (string) $row['parent_id'], $row['product_type'] === null ? null : (string) $row['product_type'], (int) $row['version']);
    }
}
