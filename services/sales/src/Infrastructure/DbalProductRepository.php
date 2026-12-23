<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Doctrine\DBAL\Connection;
use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;
use Gnango\Sales\Application\ProductRepository;
use Gnango\Sales\Domain\ProductRef;
use Gnango\Sales\Domain\VariantInfo;

final readonly class DbalProductRepository implements ProductRepository
{
    private const COLUMNS = 'product_id, shop_id, name, description, brand, images, video, active, published, variants, version, tax_rate, category_id, discount';

    public function __construct(private Connection $connection)
    {
    }

    public function get(string $shopId, string $productId, bool $lock = false): ?ProductRef
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM product_refs WHERE shop_id = ? AND product_id = ?'.($lock ? ' FOR UPDATE' : ''), [$shopId, $productId]);

        return $row === false ? null : $this->product($row);
    }

    public function byVariant(string $shopId, string $variantId): ?ProductRef
    {
        $productId = $this->connection->fetchOne('SELECT product_id FROM variant_refs WHERE shop_id = ? AND variant_id = ?', [$shopId, $variantId]);

        return $productId === false ? null : $this->get($shopId, (string) $productId);
    }

    public function upsert(ProductRef $p): void
    {
        $variants = [];
        foreach ($p->variants as $id => $v) {
            $variants[$id] = ['sku' => $v->sku, 'attributes' => (object) $v->attributes, 'title' => $v->title, 'prices' => array_map(static fn (Money $m): array => $m->toArray(), $v->prices)];
        }
        $this->connection->executeStatement(
            'INSERT INTO product_refs (product_id, shop_id, name, description, brand, images, video, active, published, variants, version, tax_rate, category_id, discount)
             VALUES (?, ?, ?, ?, ?, ?::jsonb, ?, ?::boolean, ?::boolean, ?::jsonb, ?, ?, ?, ?::jsonb)
             ON CONFLICT (product_id) DO UPDATE SET name = EXCLUDED.name, description = EXCLUDED.description, brand = EXCLUDED.brand, images = EXCLUDED.images,
                video = EXCLUDED.video, active = EXCLUDED.active, published = EXCLUDED.published, variants = EXCLUDED.variants, version = EXCLUDED.version,
                tax_rate = EXCLUDED.tax_rate, category_id = EXCLUDED.category_id, discount = EXCLUDED.discount',
            [
                $p->productId, $p->shopId, mb_substr($p->name, 0, 200), $p->description, $p->brand === null ? null : mb_substr($p->brand, 0, 120), Rows::json($p->images), $p->video,
                $p->active ? 'true' : 'false', $p->published ? 'true' : 'false', Rows::json((object) $variants), $p->version,
                $p->taxBp === null ? null : number_format($p->taxBp / 100, 2, '.', ''), $p->categoryId, $p->discount === null ? null : Rows::json($p->discount),
            ],
        );
        $this->connection->executeStatement('DELETE FROM variant_refs WHERE product_id = ?', [$p->productId]);
        foreach (array_keys($p->variants) as $variantId) {
            $this->connection->executeStatement(
                'INSERT INTO variant_refs (variant_id, shop_id, product_id) VALUES (?, ?, ?) ON CONFLICT (variant_id) DO UPDATE SET shop_id = EXCLUDED.shop_id, product_id = EXCLUDED.product_id',
                [$variantId, $p->shopId, $p->productId],
            );
        }
    }

    public function onSale(string $shopId, int $limit): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT '.self::COLUMNS.' FROM product_refs WHERE shop_id = ? AND active AND published AND variants <> \'{}\'::jsonb ORDER BY lower(name), product_id LIMIT '.$limit,
            [$shopId],
        );

        return array_map($this->product(...), $rows);
    }

    /** @param array<string, mixed> $row */
    private function product(array $row): ProductRef
    {
        /** @var array<string, array<string, mixed>> $stored */
        $stored = json_decode((string) $row['variants'], true, 16, \JSON_THROW_ON_ERROR);
        $variants = [];
        foreach ($stored as $id => $v) {
            $variants[(string) $id] = new VariantInfo(
                (string) ($v['sku'] ?? ''),
                array_map('strval', is_array($v['attributes'] ?? null) ? $v['attributes'] : []),
                array_map(static fn (array $m): Money => new Money((int) $m['amount'], Currency::from((string) $m['currency'])), array_values(is_array($v['prices'] ?? null) ? $v['prices'] : [])),
                is_string($v['title'] ?? null) ? $v['title'] : null,
            );
        }
        $discount = $row['discount'] === null ? null : json_decode((string) $row['discount'], true, 16, \JSON_THROW_ON_ERROR);

        return new ProductRef(
            (string) $row['product_id'], (string) $row['shop_id'], (string) $row['name'], Rows::string($row['description']), Rows::string($row['brand']),
            Rows::strings($row['images']), Rows::string($row['video']), Rows::bool($row['active']), Rows::bool($row['published']), $variants, (int) $row['version'],
            $row['tax_rate'] === null ? null : (int) round((float) $row['tax_rate'] * 100), Rows::string($row['category_id']), is_array($discount) ? $discount : null,
        );
    }
}
