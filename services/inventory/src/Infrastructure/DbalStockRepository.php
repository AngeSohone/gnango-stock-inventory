<?php

declare(strict_types=1);

namespace Gnango\Inventory\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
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
    private const ITEM = 'id, shop_id, variant_id, location_id, label, on_hand, reserved, min_level, version';

    public function __construct(private Connection $connection)
    {
    }

    public function defaultLocation(string $shopId): ?Location
    {
        $row = $this->connection->fetchAssociative('SELECT id, shop_id, name, is_default FROM locations WHERE shop_id = ? AND is_default', [$shopId]);

        return $row === false ? null : $this->location_(array_map('strval', $row));
    }

    public function location(string $shopId, string $id): ?Location
    {
        $row = $this->connection->fetchAssociative('SELECT id, shop_id, name, is_default FROM locations WHERE shop_id = ? AND id = ?', [$shopId, $id]);

        return $row === false ? null : $this->location_($row);
    }

    public function addLocation(Location $location): void
    {
        // two first requests may both create the default location: the unique index lets one win, the other reads it
        $this->connection->executeStatement(
            'INSERT INTO locations (id, shop_id, name, is_default) VALUES (?, ?, ?, ?) ON CONFLICT DO NOTHING',
            [$location->id, $location->shopId, $location->name, $location->isDefault],
            [1 => \Doctrine\DBAL\ParameterType::STRING, 3 => \Doctrine\DBAL\ParameterType::BOOLEAN],
        );
    }

    public function item(string $shopId, string $variantId, string $locationId, bool $lock = false): ?StockItem
    {
        $row = $this->connection->fetchAssociative(
            'SELECT '.self::ITEM.' FROM stock_items WHERE shop_id = ? AND variant_id = ? AND location_id = ?'.($lock ? ' FOR UPDATE' : ''),
            [$shopId, $variantId, $locationId],
        );

        return $row === false ? null : $this->item_($row);
    }

    public function save(StockItem $item): void
    {
        try {
            $this->connection->executeStatement(
                'INSERT INTO stock_items (id, shop_id, variant_id, location_id, label, on_hand, reserved, min_level, version)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON CONFLICT (id) DO UPDATE SET on_hand = EXCLUDED.on_hand, reserved = EXCLUDED.reserved, version = EXCLUDED.version',
                [$item->id, $item->shopId, $item->variantId, $item->locationId, $item->label, $item->onHand(), $item->reserved(), $item->minLevel, $item->version()],
            );
        } catch (UniqueConstraintViolationException) {
            // two first movements of the same variant at once: the database constraint decides, the caller retries
            throw new AlreadyExists('this stock item was just created by another request, retry');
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
            'occurred_at' => $m->occurredAt->format('Y-m-d H:i:sP'),
            'reference' => $m->reference,
            'note' => $m->note,
            'actor_id' => $m->actorId,
        ]);
    }

    public function items(string $shopId, int $limit): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT '.self::ITEM.' FROM stock_items WHERE shop_id = ? ORDER BY id DESC LIMIT '.$limit, [$shopId]);

        return array_map($this->item_(...), $rows);
    }

    public function movements(string $shopId, string $variantId, int $limit): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, shop_id, variant_id, location_id, quantity, reason, on_hand_after, occurred_at, reference, note, actor_id
             FROM stock_movements WHERE shop_id = ? AND variant_id = ? ORDER BY id DESC LIMIT '.$limit,
            [$shopId, $variantId],
        );

        return array_map(static fn (array $r): StockMovement => new StockMovement(
            (string) $r['id'],
            (string) $r['shop_id'],
            (string) $r['variant_id'],
            (string) $r['location_id'],
            (int) $r['quantity'],
            MovementReason::from((string) $r['reason']),
            (int) $r['on_hand_after'],
            new \DateTimeImmutable((string) $r['occurred_at']),
            $r['reference'] === null ? null : (string) $r['reference'],
            $r['note'] === null ? null : (string) $r['note'],
            $r['actor_id'] === null ? null : (string) $r['actor_id'],
        ), $rows);
    }

    /** @param array<string, mixed> $row */
    private function location_(array $row): Location
    {
        $default = $row['is_default'];

        return new Location((string) $row['id'], (string) $row['shop_id'], (string) $row['name'], $default === true || $default === 't' || $default === '1' || $default === 1);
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
            (int) $row['min_level'],
            (int) $row['version'],
        );
    }
}
