<?php

declare(strict_types=1);

namespace Gnango\Catalog\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Gnango\Catalog\Application\ProductRepository;
use Gnango\Catalog\Domain\Product;
use Gnango\Catalog\Domain\Variant;
use Gnango\Kernel\Error\AlreadyExists;
use Gnango\Kernel\Money\Money;

/**
 * PostgreSQL. The `shop_id` conditions are a second line: row-level security (set by the unit of work) is
 * the first, so even a forgotten WHERE can never show another shop's rows.
 */
final readonly class DbalProductRepository implements ProductRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function add(Product $product): void
    {
        try {
            $this->connection->insert('products', [
                'id' => $product->id,
                'shop_id' => $product->shopId,
                'name' => $product->name,
                'created_at' => $product->createdAt->format('Y-m-d H:i:sP'),
            ]);
            foreach ($product->variants as $position => $variant) {
                $this->connection->insert('variants', [
                    'id' => $variant->id,
                    'product_id' => $product->id,
                    'shop_id' => $product->shopId,
                    'sku' => $variant->sku,
                    'name' => $variant->name,
                    'price_amount' => $variant->price->amount,
                    'price_currency' => $variant->price->currency->value,
                    'position' => $position,
                ]);
            }
        } catch (UniqueConstraintViolationException) {
            // two requests created the same reference at once: the database constraint decides
            throw new AlreadyExists('a reference is already used in this shop');
        }
    }

    public function get(string $shopId, string $id): ?Product
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM products WHERE id = ? AND shop_id = ?', [$id, $shopId]);

        return $row === false ? null : $this->hydrate([$row])[0];
    }

    public function list(string $shopId, int $limit): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT * FROM products WHERE shop_id = ? ORDER BY id DESC LIMIT ?',
            [$shopId, $limit],
        );

        return $this->hydrate($rows);
    }

    public function skuTaken(string $shopId, string $sku): bool
    {
        return $this->connection->fetchOne('SELECT 1 FROM variants WHERE shop_id = ? AND sku = ?', [$shopId, $sku]) !== false;
    }

    /**
     * One query for all the variants (no N+1).
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return list<Product>
     */
    private function hydrate(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $ids = array_map(static fn (array $r): string => (string) $r['id'], $rows);
        $variants = [];
        $stmt = $this->connection->executeQuery(
            'SELECT * FROM variants WHERE product_id IN (?) ORDER BY product_id, position',
            [$ids],
            [\Doctrine\DBAL\ArrayParameterType::STRING],
        );
        foreach ($stmt->iterateAssociative() as $v) {
            $variants[(string) $v['product_id']][] = new Variant(
                (string) $v['id'],
                (string) $v['sku'],
                $v['name'] === null ? null : (string) $v['name'],
                Money::of((int) $v['price_amount'], (string) $v['price_currency']),
            );
        }

        return array_map(
            static fn (array $r): Product => Product::restore(
                (string) $r['id'],
                (string) $r['shop_id'],
                (string) $r['name'],
                $variants[(string) $r['id']] ?? [],
                new \DateTimeImmutable((string) $r['created_at']),
            ),
            $rows,
        );
    }
}
