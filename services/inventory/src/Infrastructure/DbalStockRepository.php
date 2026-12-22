<?php

declare(strict_types=1);

namespace Gnango\Inventory\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Gnango\Inventory\Application\CategoryStock;
use Gnango\Inventory\Application\LocationValue;
use Gnango\Inventory\Application\Provenance;
use Gnango\Inventory\Application\StockRepository;
use Gnango\Inventory\Domain\Location;
use Gnango\Inventory\Domain\MovementReason;
use Gnango\Inventory\Domain\StockItem;
use Gnango\Inventory\Domain\StockMovement;
use Gnango\Kernel\Error\AlreadyExists;

/**
 * PostgreSQL. The `shop_id` conditions are a second line: row-level security (set by the unit of work) is
 * the first, so even a forgotten WHERE can never show another shop's rows.
 */
final readonly class DbalStockRepository implements StockRepository
{
    private const ITEM = 'id, shop_id, variant_id, location_id, label, on_hand, reserved, avg_cost_amount, avg_cost_currency, min_level, version, category_id';
    private const MOVEMENT = 'id, shop_id, variant_id, location_id, quantity, reason, on_hand_after, occurred_at, unit_cost_amount, unit_cost_currency, reference, note, actor_id, provider_id';
    private const LOW = ' AND min_level > 0 AND on_hand - reserved <= min_level';

    public function __construct(private Connection $connection)
    {
    }

    public function defaultLocation(string $shopId): ?Location
    {
        $row = $this->connection->fetchAssociative('SELECT id, shop_id, name, is_default, version FROM locations WHERE shop_id = ? AND is_default', [$shopId]);

        return $row === false ? null : $this->location_($row);
    }

    public function location(string $shopId, string $id): ?Location
    {
        $row = $this->connection->fetchAssociative('SELECT id, shop_id, name, is_default, version FROM locations WHERE shop_id = ? AND id = ?', [$shopId, $id]);

        return $row === false ? null : $this->location_($row);
    }

    public function addLocation(Location $location): void
    {
        // two first requests may both create the default location: the unique index lets one win, the other reads it
        $this->connection->executeStatement(
            'INSERT INTO locations (id, shop_id, name, is_default, version) VALUES (?, ?, ?, ?, ?) ON CONFLICT DO NOTHING',
            [$location->id, $location->shopId, $location->name, $location->isDefault, $location->version],
            [3 => ParameterType::BOOLEAN],
        );
    }

    public function locations(string $shopId): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT id, shop_id, name, is_default, version FROM locations WHERE shop_id = ? ORDER BY is_default DESC, lower(name), id', [$shopId]);

        return array_map($this->location_(...), $rows);
    }

    public function item(string $shopId, string $variantId, string $locationId, bool $lock = false): ?StockItem
    {
        $row = $this->connection->fetchAssociative(
            'SELECT '.self::ITEM.' FROM stock_items WHERE shop_id = ? AND variant_id = ? AND location_id = ?'.($lock ? ' FOR UPDATE' : ''),
            [$shopId, $variantId, $locationId],
        );

        return $row === false ? null : $this->item_($row);
    }

    public function forVariant(string $shopId, string $variantId): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT '.self::ITEM.' FROM stock_items WHERE shop_id = ? AND variant_id = ? ORDER BY id', [$shopId, $variantId]);

        return array_map($this->item_(...), $rows);
    }

    public function save(StockItem $item): void
    {
        $cost = $item->avgCost();
        try {
            $this->connection->executeStatement(
                'INSERT INTO stock_items (id, shop_id, variant_id, location_id, label, on_hand, reserved, avg_cost_amount, avg_cost_currency, min_level, version, category_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON CONFLICT (id) DO UPDATE SET label = EXCLUDED.label, on_hand = EXCLUDED.on_hand, reserved = EXCLUDED.reserved,
                     avg_cost_amount = EXCLUDED.avg_cost_amount, avg_cost_currency = EXCLUDED.avg_cost_currency,
                     min_level = EXCLUDED.min_level, version = EXCLUDED.version, category_id = EXCLUDED.category_id',
                [$item->id, $item->shopId, $item->variantId, $item->locationId, $item->label(), $item->onHand(), $item->reserved(), $cost?->amount, $cost?->currency->value, $item->minLevel(), $item->version(), $item->categoryId()],
            );
        } catch (UniqueConstraintViolationException) {
            // two first movements of the same variant at once: the database constraint decides, the caller retries
            throw new AlreadyExists('this stock item was just created by another request, retry', 'CONCURRENT_CREATE');
        }
    }

    public function addMovement(StockMovement $m): void
    {
        $this->connection->insert('stock_movements', [
            'id' => $m->id,
            'shop_id' => $m->shopId,
            'variant_id' => $m->variantId,
            'location_id' => $m->locationId,
            'quantity' => $m->quantity,
            'reason' => $m->reason->value,
            'on_hand_after' => $m->onHandAfter,
            'occurred_at' => Rows::stamp($m->occurredAt),
            'unit_cost_amount' => $m->unitCost?->amount,
            'unit_cost_currency' => $m->unitCost?->currency->value,
            'reference' => $m->reference,
            'note' => $m->note,
            'actor_id' => $m->actorId,
            'provider_id' => $m->providerId,
        ]);
    }

    public function search(string $shopId, ?string $locationId, bool $lowOnly, ?array $variantIds, ?string $after, int $limit, ?string $category = null): array
    {
        $sql = 'SELECT '.self::ITEM.' FROM stock_items WHERE shop_id = :shop';
        $params = ['shop' => $shopId, 'limit' => $limit];
        $types = ['limit' => ParameterType::INTEGER];
        if ($locationId !== null) {
            $sql .= ' AND location_id = :location';
            $params['location'] = $locationId;
        }
        if ($lowOnly) {
            $sql .= self::LOW;
        }
        if ($variantIds !== null) {
            if ($variantIds === []) {
                return [];
            }
            $sql .= ' AND variant_id::text IN (:variants)';
            $params['variants'] = $variantIds;
            $types['variants'] = \Doctrine\DBAL\ArrayParameterType::STRING;
        }
        if ($category === self::UNCATEGORIZED) {
            $sql .= ' AND category_id IS NULL';
        } elseif ($category !== null) {
            $sql .= ' AND category_id = :category';
            $params['category'] = $category;
        }
        if ($after !== null) {
            $sql .= ' AND id > :after';
            $params['after'] = $after;
        }
        $rows = $this->connection->fetchAllAssociative($sql.' ORDER BY id LIMIT :limit', $params, $types);

        return array_map($this->item_(...), $rows);
    }

    public function byCategory(string $shopId, ?string $locationId, bool $lowOnly): array
    {
        $sql = 'SELECT category_id, count(*) AS lines, sum(greatest(on_hand, 0)) AS on_hand,
                       sum(greatest(on_hand, 0) * avg_cost_amount) AS value, max(avg_cost_currency) AS currency
                FROM stock_items WHERE shop_id = :shop';
        $params = ['shop' => $shopId];
        if ($locationId !== null) {
            $sql .= ' AND location_id = :location';
            $params['location'] = $locationId;
        }
        if ($lowOnly) {
            $sql .= self::LOW;
        }
        $rows = $this->connection->fetchAllAssociative($sql.' GROUP BY category_id', $params);

        return array_map(static fn (array $r): CategoryStock => new CategoryStock(Rows::string($r['category_id']), (int) $r['lines'], (int) $r['on_hand'], Rows::money($r['value'], $r['currency'])), $rows);
    }

    public function byLocation(string $shopId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT location_id, count(*) AS lines, sum(greatest(on_hand, 0)) AS on_hand, sum(reserved) AS reserved,
                    sum(greatest(on_hand, 0) * avg_cost_amount) AS value, max(avg_cost_currency) AS currency
             FROM stock_items WHERE shop_id = ? GROUP BY location_id ORDER BY location_id',
            [$shopId],
        );

        return array_map(static fn (array $r): LocationValue => new LocationValue((string) $r['location_id'], (int) $r['lines'], (int) $r['on_hand'], (int) $r['reserved'], Rows::money($r['value'], $r['currency'])), $rows);
    }

    public function atLocation(string $shopId, string $locationId, ?string $category = null): array
    {
        $sql = 'SELECT '.self::ITEM.' FROM stock_items WHERE shop_id = :shop AND location_id = :location';
        $params = ['shop' => $shopId, 'location' => $locationId];
        if ($category === self::UNCATEGORIZED) {
            $sql .= ' AND category_id IS NULL';
        } elseif ($category !== null) {
            $sql .= ' AND category_id = :category';
            $params['category'] = $category;
        }

        return array_map($this->item_(...), $this->connection->fetchAllAssociative($sql.' ORDER BY id', $params));
    }

    public function movements(string $shopId, ?string $variantId, ?string $after, int $limit): array
    {
        $sql = 'SELECT '.self::MOVEMENT.' FROM stock_movements WHERE shop_id = :shop';
        $params = ['shop' => $shopId, 'limit' => $limit];
        if ($variantId !== null) {
            $sql .= ' AND variant_id = :variant';
            $params['variant'] = $variantId;
        }
        if ($after !== null) {
            $sql .= ' AND id < :after';
            $params['after'] = $after;
        }
        $rows = $this->connection->fetchAllAssociative($sql.' ORDER BY id DESC LIMIT :limit', $params, ['limit' => ParameterType::INTEGER]);

        return array_map(static fn (array $r): StockMovement => new StockMovement(
            (string) $r['id'],
            (string) $r['shop_id'],
            (string) $r['variant_id'],
            (string) $r['location_id'],
            (int) $r['quantity'],
            MovementReason::from((string) $r['reason']),
            (int) $r['on_hand_after'],
            Rows::time($r['occurred_at']),
            Rows::money($r['unit_cost_amount'], $r['unit_cost_currency']),
            Rows::string($r['reference']),
            Rows::string($r['note']),
            Rows::string($r['actor_id']),
            Rows::string($r['provider_id']),
        ), $rows);
    }

    public function hasMovements(string $shopId, string $variantId): bool
    {
        return $this->connection->fetchOne('SELECT 1 FROM stock_movements WHERE shop_id = ? AND variant_id = ? LIMIT 1', [$shopId, $variantId]) !== false;
    }

    public function provenance(string $shopId, string $variantId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            "SELECT provider_id, sum(quantity) AS quantity, count(*) AS receptions, min(occurred_at) AS first_at, max(occurred_at) AS last_at,
                    (array_agg(unit_cost_amount ORDER BY occurred_at DESC, id DESC))[1] AS cost,
                    (array_agg(unit_cost_currency ORDER BY occurred_at DESC, id DESC))[1] AS currency
             FROM stock_movements WHERE shop_id = ? AND variant_id = ? AND reason = 'supply'
             GROUP BY provider_id ORDER BY max(occurred_at) DESC",
            [$shopId, $variantId],
        );

        return array_map(static fn (array $r): Provenance => new Provenance(Rows::string($r['provider_id']), (int) $r['quantity'], (int) $r['receptions'], Rows::time($r['first_at']), Rows::time($r['last_at']), Rows::money($r['cost'], $r['currency'])), $rows);
    }

    /** @param array<string, mixed> $row */
    private function location_(array $row): Location
    {
        return new Location((string) $row['id'], (string) $row['shop_id'], (string) $row['name'], Rows::bool($row['is_default']), (int) $row['version']);
    }

    /** @param array<string, mixed> $row */
    private function item_(array $row): StockItem
    {
        return StockItem::restore(
            (string) $row['id'],
            (string) $row['shop_id'],
            (string) $row['variant_id'],
            (string) $row['location_id'],
            (string) $row['label'],
            (int) $row['on_hand'],
            (int) $row['reserved'],
            Rows::money($row['avg_cost_amount'], $row['avg_cost_currency']),
            (int) $row['min_level'],
            (int) $row['version'],
            Rows::string($row['category_id']),
        );
    }
}
