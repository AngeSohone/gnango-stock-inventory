<?php

declare(strict_types=1);

namespace Gnango\Inventory\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Gnango\Inventory\Application\VariantRefRepository;
use Gnango\Inventory\Domain\VariantRef;

final readonly class DbalVariantRefRepository implements VariantRefRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function save(VariantRef $ref): void
    {
        $this->connection->executeStatement(
            'INSERT INTO variant_refs (variant_id, shop_id, product_id, label, min_stock, active, category_id) VALUES (?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (variant_id) DO UPDATE SET product_id = EXCLUDED.product_id, label = EXCLUDED.label, min_stock = EXCLUDED.min_stock,
                 active = EXCLUDED.active, category_id = EXCLUDED.category_id',
            [$ref->variantId, $ref->shopId, $ref->productId, $ref->label, $ref->minStock, $ref->active, $ref->categoryId],
            [5 => ParameterType::BOOLEAN],
        );
    }

    public function find(string $shopId, string $variantId): ?VariantRef
    {
        $row = $this->connection->fetchAssociative('SELECT variant_id, shop_id, product_id, label, min_stock, active, category_id FROM variant_refs WHERE shop_id = ? AND variant_id = ?', [$shopId, $variantId]);

        return $row === false ? null : new VariantRef((string) $row['variant_id'], (string) $row['shop_id'], (string) $row['product_id'], (string) $row['label'], (int) $row['min_stock'], Rows::bool($row['active']), Rows::string($row['category_id']));
    }
}
