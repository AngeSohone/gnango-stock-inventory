<?php

declare(strict_types=1);

namespace Gnango\Catalog\Infrastructure;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Gnango\Catalog\Application\ProductRepository;
use Gnango\Catalog\Domain\Barcode;
use Gnango\Catalog\Domain\Product;
use Gnango\Catalog\Domain\QrCode;
use Gnango\Catalog\Domain\Sku;
use Gnango\Catalog\Domain\Unit;
use Gnango\Catalog\Domain\Variant;
use Gnango\Kernel\Error\VersionConflict;
use Gnango\Kernel\Money\Money;

/**
 * PostgreSQL. The `shop_id` conditions are a second line: row-level security (set by the unit of work) is the first, so even a
 * forgotten WHERE can never show another shop's rows.
 */
final readonly class DbalProductRepository implements ProductRepository
{
    private const FUZZY = 0.4; // pg_trgm word_similarity: "vliso" still finds "Wax Vlisco"

    public function __construct(private Connection $connection)
    {
    }

    public function add(Product $product): void
    {
        $this->connection->executeStatement(
            'INSERT INTO products (id, shop_id, name, version, created_at, category_id, brand, description, unit, tax_rate, discount, images, video, active, published, provider_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?::jsonb, ?, ?, ?, ?)',
            [$product->id, $product->shopId, $product->name(), $product->version(), $product->createdAt->format('Y-m-d H:i:sP'), ...$this->columns($product)],
            [13 => ParameterType::BOOLEAN, 14 => ParameterType::BOOLEAN],
        );
        $this->writeVariants($product);
    }

    public function update(Product $product): void
    {
        $changed = $this->connection->executeStatement(
            'UPDATE products SET name = ?, version = ?, category_id = ?, brand = ?, description = ?, unit = ?, tax_rate = ?, discount = ?::jsonb, images = ?::jsonb, video = ?, active = ?, published = ?, provider_id = ?
             WHERE id = ? AND shop_id = ? AND version = ?',
            [$product->name(), $product->version(), ...$this->columns($product), $product->id, $product->shopId, $product->version() - 1],
            [10 => ParameterType::BOOLEAN, 11 => ParameterType::BOOLEAN],
        );
        if ($changed === 0) {
            throw new VersionConflict('the resource was modified by someone else');
        }
        $this->writeVariants($product);
    }

    public function saveCosts(Product $product): void
    {
        foreach ($product->variants() as $variant) {
            $this->connection->executeStatement(
                'UPDATE variants SET cost_amount = ?, cost_currency = ? WHERE id = ? AND shop_id = ?',
                [$variant->costPrice?->amount, $variant->costPrice?->currency->value, $variant->id, $product->shopId],
            );
        }
    }

    public function get(string $shopId, string $id, bool $lock = false): ?Product
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM products WHERE id = ? AND shop_id = ?'.($lock ? ' FOR UPDATE' : ''), [$id, $shopId]);

        return $row === false ? null : $this->hydrate([$row])[0];
    }

    public function byVariant(string $shopId, string $variantId): ?Product
    {
        $id = $this->connection->fetchOne('SELECT product_id FROM variants WHERE id = ? AND shop_id = ?', [$variantId, $shopId]);

        return $id === false ? null : $this->get($shopId, (string) $id);
    }

    public function byCode(string $shopId, string $code): ?Product
    {
        $id = $this->connection->fetchOne(
            'SELECT product_id FROM variants WHERE shop_id = ? AND (sku = ? OR barcode = ? OR qr_code = ?) ORDER BY position LIMIT 1',
            [$shopId, strtoupper($code), $code, $code],
        );

        return $id === false ? null : $this->get($shopId, (string) $id);
    }

    public function takenSkus(string $shopId, array $skus, ?string $excludingProduct = null): array
    {
        return $this->taken($shopId, 'sku', $skus, $excludingProduct);
    }

    public function takenQrCodes(string $shopId, array $codes, ?string $excludingProduct = null): array
    {
        return $this->taken($shopId, 'qr_code', $codes, $excludingProduct);
    }

    public function search(string $shopId, ?string $query, ?string $categoryId, ?bool $active, ?string $after, int $limit, ?string $providerId = null): array
    {
        $where = ['p.shop_id = :shop'];
        $params = ['shop' => $shopId, 'limit' => $limit];
        $types = ['active' => ParameterType::BOOLEAN, 'limit' => ParameterType::INTEGER];
        if ($active !== null) {
            $where[] = 'p.active = :active';
            $params['active'] = $active;
        }
        if ($categoryId !== null) {
            $where[] = 'p.category_id = :category';
            $params['category'] = $categoryId;
        }
        if ($providerId !== null) {
            $where[] = 'p.provider_id = :provider';
            $params['provider'] = $providerId;
        }
        $order = 'p.id';
        $term = trim((string) $query);
        if ($term !== '') {
            $words = array_slice(preg_match_all('/[\p{L}\p{N}_]+/u', mb_strtolower($term), $m) > 0 ? $m[0] : [], 0, 8);
            $similarity = 'word_similarity(gnango_unaccent(lower(:q)), gnango_unaccent(lower(concat_ws(\' \', p.name, p.brand))))';
            $tsquery = "to_tsquery('simple'::regconfig, gnango_unaccent(:tsq))";
            $match = $words === [] ? "{$similarity} >= ".self::FUZZY : "(p.search @@ {$tsquery} OR {$similarity} >= ".self::FUZZY.')';
            $rank = $words === [] ? $similarity : "greatest(ts_rank(p.search, {$tsquery}), {$similarity})";
            $where[] = "({$match} OR p.id IN (SELECT product_id FROM variants WHERE shop_id = :shop AND (sku LIKE :prefix OR barcode = :code OR qr_code = :code)))";
            $params += ['q' => $term, 'code' => $term, 'prefix' => addcslashes(strtoupper($term), '%_\\').'%'];
            if ($words !== []) {
                $params['tsq'] = implode(' & ', array_map(static fn (string $w): string => $w.':*', $words));
            }
            $order = "{$rank} DESC, p.id";
        } elseif ($after !== null) {
            $where[] = 'p.id > :after';
            $params['after'] = $after;
        }
        $rows = $this->connection->fetchAllAssociative('SELECT p.* FROM products p WHERE '.implode(' AND ', $where)." ORDER BY {$order} LIMIT :limit", $params, $types);

        return $this->hydrate($rows);
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    private function taken(string $shopId, string $column, array $values, ?string $excluding): array
    {
        if ($values === []) {
            return [];
        }
        $sql = "SELECT DISTINCT {$column} FROM variants WHERE shop_id = ? AND {$column} IN (?)".($excluding === null ? '' : ' AND product_id <> ?');
        $params = [$shopId, $values] + ($excluding === null ? [] : [2 => $excluding]);
        $types = [1 => ArrayParameterType::STRING];

        return array_map('strval', $this->connection->executeQuery($sql, $params, $types)->fetchFirstColumn());
    }

    /** @return list<mixed> the detail columns, in the order of the INSERT and UPDATE statements */
    private function columns(Product $p): array
    {
        $values = [
            $p->categoryId(), $p->brand(), $p->description(), $p->unit()->value, $p->taxRate(),
            $p->discount() === null ? null : json_encode($p->discount(), JSON_THROW_ON_ERROR),
            json_encode($p->images(), JSON_THROW_ON_ERROR), $p->video(), $p->active(), $p->published(), $p->providerId(),
        ];

        return $values;
    }

    private function writeVariants(Product $product): void
    {
        $this->connection->executeStatement('DELETE FROM variants WHERE product_id = ?', [$product->id]);
        foreach ($product->variants() as $position => $v) {
            $this->connection->executeStatement(
                'INSERT INTO variants (id, product_id, shop_id, sku, title, position, prices, barcode, qr_code, attributes, min_stock, active, cost_amount, cost_currency)
                 VALUES (?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?, ?::jsonb, ?, ?, ?, ?)',
                [
                    $v->id, $product->id, $product->shopId, $v->sku->value, $v->title, $position,
                    json_encode(array_values(array_map(static fn (Money $m): array => $m->toArray(), $v->prices)), JSON_THROW_ON_ERROR),
                    $v->barcode?->value, $v->qrCode?->value,
                    json_encode($v->attributes === [] ? new \stdClass() : $v->attributes, JSON_THROW_ON_ERROR),
                    $v->minStock, $v->active, $v->costPrice?->amount, $v->costPrice?->currency->value,
                ],
                [11 => ParameterType::BOOLEAN],
            );
        }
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
        $stmt = $this->connection->executeQuery('SELECT * FROM variants WHERE product_id IN (?) ORDER BY product_id, position', [$ids], [ArrayParameterType::STRING]);
        foreach ($stmt->iterateAssociative() as $v) {
            $prices = [];
            foreach (json_decode((string) $v['prices'], true, 512, JSON_THROW_ON_ERROR) as $price) {
                $prices[(string) $price['currency']] = Money::of((int) $price['amount'], (string) $price['currency']);
            }
            $attributes = json_decode((string) $v['attributes'], true, 512, JSON_THROW_ON_ERROR);
            $variants[(string) $v['product_id']][] = new Variant(
                (string) $v['id'],
                new Sku((string) $v['sku']),
                $prices,
                is_array($attributes) ? array_map('strval', $attributes) : [],
                $v['barcode'] === null ? null : new Barcode((string) $v['barcode']),
                $v['qr_code'] === null ? null : new QrCode((string) $v['qr_code']),
                (int) $v['min_stock'],
                (bool) $v['active'],
                $v['cost_amount'] === null ? null : Money::of((int) $v['cost_amount'], trim((string) $v['cost_currency'])),
                $v['title'] === null ? null : (string) $v['title'],
            );
        }

        return array_map(static function (array $r) use ($variants): Product {
            $discount = $r['discount'] === null ? null : json_decode((string) $r['discount'], true, 512, JSON_THROW_ON_ERROR);

            return Product::restore(
                (string) $r['id'], (string) $r['shop_id'], (string) $r['name'], $variants[(string) $r['id']] ?? [],
                $r['category_id'] === null ? null : (string) $r['category_id'],
                $r['brand'] === null ? null : (string) $r['brand'],
                $r['description'] === null ? null : (string) $r['description'],
                Unit::from((string) $r['unit']),
                $r['tax_rate'] === null ? null : (string) $r['tax_rate'],
                is_array($discount) ? $discount : null,
                array_values(array_map('strval', json_decode((string) $r['images'], true, 512, JSON_THROW_ON_ERROR))),
                $r['video'] === null ? null : (string) $r['video'],
                (bool) $r['active'], (bool) $r['published'],
                $r['provider_id'] === null ? null : (string) $r['provider_id'],
                (int) $r['version'],
                new \DateTimeImmutable((string) $r['created_at']),
            );
        }, $rows);
    }
}
