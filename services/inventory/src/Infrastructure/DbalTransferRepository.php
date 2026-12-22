<?php

declare(strict_types=1);

namespace Gnango\Inventory\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Gnango\Inventory\Application\TransferRepository;
use Gnango\Inventory\Domain\Transfer;
use Gnango\Inventory\Domain\TransferLine;

final readonly class DbalTransferRepository implements TransferRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function add(Transfer $t): void
    {
        $lines = Rows::json(array_map(static fn (TransferLine $l): array => [
            'variant_id' => $l->variantId,
            'label' => $l->label,
            'quantity' => $l->quantity,
            'unit_cost' => $l->unitCost?->amount,
            'currency' => $l->unitCost?->currency->value,
        ], $t->lines));
        $this->connection->executeStatement(
            'INSERT INTO transfers (id, shop_id, from_location_id, to_location_id, lines, occurred_at, by_user, note) VALUES (?, ?, ?, ?, ?::jsonb, ?, ?, ?)',
            [$t->id, $t->shopId, $t->fromLocationId, $t->toLocationId, $lines, Rows::stamp($t->occurredAt), $t->by, $t->note],
        );
    }

    public function search(string $shopId, ?string $after, int $limit): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT * FROM transfers WHERE shop_id = :shop'.($after === null ? '' : ' AND id < :after').' ORDER BY id DESC LIMIT :limit',
            ['shop' => $shopId, 'limit' => $limit] + ($after === null ? [] : ['after' => $after]),
            ['limit' => ParameterType::INTEGER],
        );

        return array_map(static function (array $r): Transfer {
            $lines = array_map(static fn (array $l): TransferLine => new TransferLine((string) $l['variant_id'], (string) $l['label'], (int) $l['quantity'], Rows::money($l['unit_cost'] ?? null, $l['currency'] ?? null)), Rows::lines($r['lines']));

            return Transfer::restore((string) $r['id'], (string) $r['shop_id'], (string) $r['from_location_id'], (string) $r['to_location_id'], $lines, Rows::time($r['occurred_at']), (string) $r['by_user'], Rows::string($r['note']));
        }, $rows);
    }
}
