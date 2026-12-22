<?php

declare(strict_types=1);

namespace Gnango\Inventory\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Gnango\Inventory\Application\CountRepository;
use Gnango\Inventory\Domain\CountLine;
use Gnango\Inventory\Domain\CountStatus;
use Gnango\Inventory\Domain\StockCount;
use Gnango\Kernel\Error\VersionConflict;

final readonly class DbalCountRepository implements CountRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function get(string $shopId, string $id, bool $lock = false): ?StockCount
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM stock_counts WHERE shop_id = ? AND id = ?'.($lock ? ' FOR UPDATE' : ''), [$shopId, $id]);

        return $row === false ? null : $this->hydrate($row);
    }

    public function add(StockCount $c): void
    {
        $this->connection->executeStatement(
            'INSERT INTO stock_counts (id, shop_id, location_id, name, category_id, status, lines, created_at, created_by, validated_at, validated_by, version)
             VALUES (?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?, ?, ?, ?)',
            [$c->id, $c->shopId, $c->locationId, $c->name, $c->categoryId, $c->status()->value, $this->lines($c), Rows::stamp($c->createdAt), $c->createdBy, Rows::stamp($c->validatedAt()), $c->validatedBy(), $c->version()],
        );
    }

    public function update(StockCount $c): void
    {
        $changed = $this->connection->executeStatement(
            'UPDATE stock_counts SET status = ?, lines = ?::jsonb, validated_at = ?, validated_by = ?, version = ? WHERE id = ? AND shop_id = ? AND version = ?',
            [$c->status()->value, $this->lines($c), Rows::stamp($c->validatedAt()), $c->validatedBy(), $c->version(), $c->id, $c->shopId, $c->version() - 1],
        );
        if ($changed === 0) {
            throw new VersionConflict('the resource was modified by someone else');
        }
    }

    public function search(string $shopId, ?CountStatus $status, ?string $after, int $limit): array
    {
        $sql = 'SELECT * FROM stock_counts WHERE shop_id = :shop';
        $params = ['shop' => $shopId, 'limit' => $limit];
        if ($status !== null) {
            $sql .= ' AND status = :status';
            $params['status'] = $status->value;
        }
        if ($after !== null) {
            $sql .= ' AND id < :after';
            $params['after'] = $after;
        }
        $rows = $this->connection->fetchAllAssociative($sql.' ORDER BY id DESC LIMIT :limit', $params, ['limit' => ParameterType::INTEGER]);

        return array_map($this->hydrate(...), $rows);
    }

    private function lines(StockCount $c): string
    {
        return Rows::json(array_map(static fn (CountLine $l): array => [
            'variant_id' => $l->variantId,
            'label' => $l->label,
            'expected' => $l->expected,
            'counted' => $l->counted,
            'unit_cost' => $l->unitCost?->amount,
            'currency' => $l->unitCost?->currency->value,
        ], $c->lines()));
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): StockCount
    {
        $lines = array_map(static fn (array $l): CountLine => new CountLine((string) $l['variant_id'], (string) $l['label'], (int) $l['expected'], Rows::money($l['unit_cost'] ?? null, $l['currency'] ?? null), isset($l['counted']) ? (int) $l['counted'] : null), Rows::lines($row['lines']));

        return StockCount::restore(
            (string) $row['id'],
            (string) $row['shop_id'],
            (string) $row['location_id'],
            $lines,
            Rows::time($row['created_at']),
            (string) $row['created_by'],
            (string) $row['name'],
            Rows::string($row['category_id']),
            CountStatus::from((string) $row['status']),
            Rows::optionalTime($row['validated_at']),
            Rows::string($row['validated_by']),
            (int) $row['version'],
        );
    }
}
