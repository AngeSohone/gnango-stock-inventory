<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Doctrine\DBAL\Connection;
use Gnango\Sales\Application\VariantRefRepository;

final readonly class DbalVariantRefRepository implements VariantRefRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function save(string $shopId, string $variantId, string $productId, string $productName, string $sku, string $label, int $priceAmount, string $priceCurrency): void
    {
        $this->connection->executeStatement(
            'INSERT INTO variant_refs (variant_id, shop_id, product_id, product_name, sku, label, price_amount, price_currency) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (variant_id) DO UPDATE SET product_name = EXCLUDED.product_name, sku = EXCLUDED.sku, label = EXCLUDED.label, price_amount = EXCLUDED.price_amount, price_currency = EXCLUDED.price_currency',
            [$variantId, $shopId, $productId, $productName, $sku, $label, $priceAmount, $priceCurrency],
        );
    }

    public function products(string $shopId, int $limit): array
    {
        $products = [];
        foreach ($this->connection->fetchAllAssociative('SELECT DISTINCT product_id, product_name FROM variant_refs WHERE shop_id = ? ORDER BY product_id LIMIT '.$limit, [$shopId]) as $row) {
            $products[(string) $row['product_id']] = (string) $row['product_name'];
        }

        return $products;
    }

    public function find(string $shopId, string $variantId): ?array
    {
        $row = $this->connection->fetchAssociative('SELECT product_id, product_name, sku, label, price_amount, price_currency FROM variant_refs WHERE shop_id = ? AND variant_id = ?', [$shopId, $variantId]);

        return $row === false ? null : ['product_id' => (string) $row['product_id'], 'product_name' => (string) $row['product_name'], 'sku' => (string) $row['sku'], 'label' => (string) $row['label'], 'price_amount' => (int) $row['price_amount'], 'price_currency' => (string) $row['price_currency']];
    }
}
