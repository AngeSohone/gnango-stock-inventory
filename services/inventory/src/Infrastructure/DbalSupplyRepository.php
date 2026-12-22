<?php

declare(strict_types=1);

namespace Gnango\Inventory\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Gnango\Inventory\Application\SupplyRepository;
use Gnango\Inventory\Domain\Supply;
use Gnango\Inventory\Domain\SupplyLine;
use Gnango\Inventory\Domain\SupplyStatus;
use Gnango\Kernel\Error\VersionConflict;
use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;

final readonly class DbalSupplyRepository implements SupplyRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function get(string $shopId, string $id, bool $lock = false): ?Supply
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM supplies WHERE shop_id = ? AND id = ?'.($lock ? ' FOR UPDATE' : ''), [$shopId, $id]);

        return $row === false ? null : $this->hydrate($row);
    }

    public function add(Supply $supply): void
    {
        $this->connection->executeStatement(
            'INSERT INTO supplies (id, shop_id, status, currency, provider_id, reference, notes, lines, fees, discount, location_id, received_at, version)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?, ?, ?, ?)',
            $this->values($supply),
        );
    }

    public function update(Supply $supply): void
    {
        $values = $this->values($supply);
        $changed = $this->connection->executeStatement(
            'UPDATE supplies SET status = ?, provider_id = ?, reference = ?, notes = ?, lines = ?::jsonb, fees = ?, discount = ?, location_id = ?, received_at = ?, version = ?
             WHERE id = ? AND shop_id = ? AND version = ?',
            [$values[2], $values[4], $values[5], $values[6], $values[7], $values[8], $values[9], $values[10], $values[11], $values[12], $supply->id, $supply->shopId, $supply->version() - 1],
        );
        if ($changed === 0) {
            throw new VersionConflict('the resource was modified by someone else');
        }
    }

    public function search(string $shopId, ?SupplyStatus $status, ?string $providerId, ?string $after, int $limit): array
    {
        $sql = 'SELECT * FROM supplies WHERE shop_id = :shop';
        $params = ['shop' => $shopId, 'limit' => $limit];
        if ($status !== null) {
            $sql .= ' AND status = :status';
            $params['status'] = $status->value;
        }
        if ($providerId !== null) {
            $sql .= ' AND provider_id = :provider';
            $params['provider'] = $providerId;
        }
        if ($after !== null) {
            $sql .= ' AND id < :after';
            $params['after'] = $after;
        }
        $rows = $this->connection->fetchAllAssociative($sql.' ORDER BY id DESC LIMIT :limit', $params, ['limit' => ParameterType::INTEGER]);

        return array_map($this->hydrate(...), $rows);
    }

    public function receivedBetween(string $shopId, \DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT * FROM supplies WHERE shop_id = ? AND received_at >= ? AND received_at < ? ORDER BY received_at',
            [$shopId, Rows::stamp($start), Rows::stamp($end)],
        );

        return array_map($this->hydrate(...), $rows);
    }

    /** @return list<mixed> */
    private function values(Supply $s): array
    {
        $lines = array_map(static fn (SupplyLine $l): array => [
            'id' => $l->id,
            'variant_id' => $l->variantId,
            'label' => $l->label,
            'quantity_ordered' => $l->quantityOrdered,
            'quantity_received' => $l->quantityReceived,
            'quantity_returned' => $l->quantityReturned,
            'unit_cost' => $l->unitCost->amount,
        ], $s->lines());

        return [$s->id, $s->shopId, $s->status()->value, $s->currency->value, $s->providerId(), $s->reference(), $s->notes(), Rows::json($lines), $s->fees(), $s->discount(), $s->locationId(), Rows::stamp($s->receivedAt()), $s->version()];
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): Supply
    {
        $currency = Currency::from(trim((string) $row['currency']));
        $lines = array_map(static fn (array $l): SupplyLine => new SupplyLine((string) $l['id'], (string) $l['variant_id'], (string) $l['label'], (int) $l['quantity_ordered'], new Money((int) $l['unit_cost'], $currency), (int) $l['quantity_received'], (int) $l['quantity_returned']), Rows::lines($row['lines']));

        return Supply::restore(
            (string) $row['id'],
            (string) $row['shop_id'],
            $currency,
            $lines,
            (int) $row['fees'],
            (int) $row['discount'],
            Rows::string($row['provider_id']),
            Rows::string($row['reference']),
            Rows::string($row['notes']),
            SupplyStatus::from((string) $row['status']),
            Rows::string($row['location_id']),
            Rows::optionalTime($row['received_at']),
            (int) $row['version'],
        );
    }
}
