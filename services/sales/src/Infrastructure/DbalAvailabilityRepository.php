<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Doctrine\DBAL\Connection;
use Gnango\Sales\Application\AvailabilityRepository;

final readonly class DbalAvailabilityRepository implements AvailabilityRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function set(string $shopId, string $variantId, string $locationId, int $available, int $version): void
    {
        // a late event (older stock version) leaves the row as it is
        $this->connection->executeStatement(
            'INSERT INTO availability (variant_id, location_id, shop_id, available, version) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (variant_id, location_id) DO UPDATE SET available = EXCLUDED.available, version = EXCLUDED.version
             WHERE EXCLUDED.version = 0 OR availability.version <= EXCLUDED.version',
            [$variantId, $locationId, $shopId, $available, $version],
        );
    }

    public function available(string $shopId, array $variantIds): array
    {
        if ($variantIds === []) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT variant_id, sum(available) AS available FROM availability WHERE shop_id = ? AND variant_id IN ('.implode(',', array_fill(0, count($variantIds), '?')).') GROUP BY variant_id',
            [$shopId, ...$variantIds],
        );
        $found = [];
        foreach ($rows as $row) {
            $found[(string) $row['variant_id']] = (int) $row['available'];
        }

        return $found;
    }
}
