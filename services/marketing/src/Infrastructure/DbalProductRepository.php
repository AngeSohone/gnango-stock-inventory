<?php

declare(strict_types=1);

namespace Gnango\Marketing\Infrastructure;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Gnango\Kernel\Money\Money;
use Gnango\Marketing\Application\ProductRepository;
use Gnango\Marketing\Domain\ProductRef;
use Gnango\Marketing\Domain\VariantInfo;

final readonly class DbalProductRepository implements ProductRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function get(string $shopId, string $productId): ?ProductRef
    {
        $row = $this->connection->fetchAssociative('SELECT product_id, shop_id, name, description, brand, images, active, version FROM product_refs WHERE shop_id = ? AND product_id = ?', [$shopId, $productId]);

        return $row === false ? null : $this->hydrate([$row])[0];
    }

    public function byVariant(string $shopId, string $variantId): ?ProductRef
    {
        $id = $this->connection->fetchOne('SELECT product_id FROM variant_refs WHERE shop_id = ? AND variant_id = ?', [$shopId, $variantId]);

        return $id === false ? null : $this->get($shopId, (string) $id);
    }

    public function active(string $shopId, int $limit): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT product_id, shop_id, name, description, brand, images, active, version FROM product_refs WHERE shop_id = ? AND active ORDER BY name, product_id LIMIT ?', [$shopId, $limit]);

        return $this->hydrate($rows);
    }

    public function save(ProductRef $product): void
    {
        $this->connection->executeStatement(
            'INSERT INTO product_refs (product_id, shop_id, name, description, brand, images, active, version) VALUES (?, ?, ?, ?, ?, ?::jsonb, ?, ?)
             ON CONFLICT (product_id) DO UPDATE SET name = EXCLUDED.name, description = EXCLUDED.description, brand = EXCLUDED.brand, images = EXCLUDED.images,
                active = EXCLUDED.active, version = EXCLUDED.version',
            [$product->productId, $product->shopId, $product->name, $product->description, $product->brand, Rows::json($product->images), $product->active, $product->version],
            [6 => ParameterType::BOOLEAN],
        );
        if ($product->active) { // an archived product keeps the variants it had
            $this->connection->executeStatement('DELETE FROM variant_refs WHERE product_id = ?', [$product->productId]);
            foreach ($product->variants as $id => $variant) {
                $this->connection->executeStatement(
                    'INSERT INTO variant_refs (variant_id, product_id, shop_id, sku, name, attributes, prices) VALUES (?, ?, ?, ?, ?, ?::jsonb, ?::jsonb)
                     ON CONFLICT (variant_id) DO UPDATE SET product_id = EXCLUDED.product_id, sku = EXCLUDED.sku, name = EXCLUDED.name, attributes = EXCLUDED.attributes, prices = EXCLUDED.prices',
                    [$id, $product->productId, $product->shopId, $variant->sku, $variant->name, Rows::json($variant->attributes), Rows::json(array_map(static fn (Money $m): array => $m->toArray(), $variant->prices))],
                );
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<ProductRef>
     */
    private function hydrate(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $variants = [];
        $found = $this->connection->fetchAllAssociative('SELECT variant_id, product_id, sku, name, attributes, prices FROM variant_refs WHERE product_id IN (?) ORDER BY variant_id', [array_map(static fn (array $r): string => (string) $r['product_id'], $rows)], [ArrayParameterType::STRING]);
        foreach ($found as $v) {
            $variants[(string) $v['product_id']][(string) $v['variant_id']] = new VariantInfo(
                (string) $v['sku'],
                Rows::strings($v['attributes']),
                array_map(static fn (array $p): Money => Money::of((int) $p['amount'], (string) $p['currency']), Rows::lines($v['prices'])),
                Rows::string($v['name']),
            );
        }

        return array_map(static fn (array $r): ProductRef => new ProductRef((string) $r['product_id'], (string) $r['shop_id'], (string) $r['name'], Rows::string($r['description']), Rows::string($r['brand']), Rows::strings($r['images']), Rows::bool($r['active']), $variants[(string) $r['product_id']] ?? [], (int) $r['version']), $rows);
    }
}
