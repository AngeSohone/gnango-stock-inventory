<?php

declare(strict_types=1);

namespace Gnango\Inventory\Infrastructure;

use Doctrine\DBAL\Connection;
use Gnango\Inventory\Application\VariantRefRepository;

final readonly class DbalVariantRefRepository implements VariantRefRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function save(string $shopId, string $variantId, string $productId, string $sku, string $label): void
    {
        $this->connection->executeStatement(
            'INSERT INTO variant_refs (variant_id, shop_id, product_id, sku, label) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (variant_id) DO UPDATE SET sku = EXCLUDED.sku, label = EXCLUDED.label',
            [$variantId, $shopId, $productId, $sku, $label],
        );
    }

    public function find(string $shopId, string $variantId): ?array
    {
        $row = $this->connection->fetchAssociative('SELECT sku, label, product_id FROM variant_refs WHERE shop_id = ? AND variant_id = ?', [$shopId, $variantId]);

        return $row === false ? null : ['sku' => (string) $row['sku'], 'label' => (string) $row['label'], 'product_id' => (string) $row['product_id']];
    }
}
