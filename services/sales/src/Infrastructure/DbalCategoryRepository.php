<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Doctrine\DBAL\Connection;
use Gnango\Sales\Application\CategoryRepository;
use Gnango\Sales\Domain\CategoryRef;

final readonly class DbalCategoryRepository implements CategoryRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function get(string $shopId, string $categoryId): ?CategoryRef
    {
        $row = $this->connection->fetchAssociative('SELECT category_id, shop_id, name, parent_id, version FROM category_refs WHERE shop_id = ? AND category_id = ?', [$shopId, $categoryId]);

        return $row === false ? null : $this->category($row);
    }

    public function upsert(CategoryRef $c): void
    {
        $this->connection->executeStatement(
            'INSERT INTO category_refs (category_id, shop_id, name, parent_id, version) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (category_id) DO UPDATE SET name = EXCLUDED.name, parent_id = EXCLUDED.parent_id, version = EXCLUDED.version',
            [$c->categoryId, $c->shopId, mb_substr($c->name, 0, 80), $c->parentId, $c->version],
        );
    }

    public function forShop(string $shopId): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT category_id, shop_id, name, parent_id, version FROM category_refs WHERE shop_id = ? ORDER BY lower(name), category_id', [$shopId]);

        return array_map($this->category(...), $rows);
    }

    /** @param array<string, mixed> $row */
    private function category(array $row): CategoryRef
    {
        return new CategoryRef((string) $row['category_id'], (string) $row['shop_id'], (string) $row['name'], Rows::string($row['parent_id']), (int) $row['version']);
    }
}
