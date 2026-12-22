<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Doctrine\DBAL\Connection;
use Gnango\Sales\Application\SequenceRepository;

final readonly class DbalSequenceRepository implements SequenceRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function next(string $shopId, string $name, int $year): int
    {
        // one statement: the row lock of the upsert makes two concurrent sales take two different numbers
        return (int) $this->connection->fetchOne(
            'INSERT INTO counters (shop_id, name, year, last) VALUES (?, ?, ?, 1)
             ON CONFLICT (shop_id, name, year) DO UPDATE SET last = counters.last + 1 RETURNING last',
            [$shopId, $name, $year],
        );
    }
}
