<?php

declare(strict_types=1);

namespace Gnango\Inventory\Infrastructure;

use Doctrine\DBAL\Connection;
use Gnango\Inventory\Application\IdempotencyStore;

final readonly class DbalIdempotencyStore implements IdempotencyStore
{
    public function __construct(private Connection $connection)
    {
    }

    public function find(string $shopId, string $scope, string $key): ?array
    {
        $json = $this->connection->fetchOne('SELECT response FROM idempotency_keys WHERE shop_id = ? AND scope = ? AND key = ?', [$shopId, $scope, $key]);
        if ($json === false) {
            return null;
        }
        $decoded = json_decode((string) $json, true, 512, \JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : null;
    }

    public function remember(string $shopId, string $scope, string $key, array $response, \DateTimeImmutable $now): void
    {
        // a concurrent request with the same key waits here for the first one to commit, then fails its own transaction and is retried
        $this->connection->executeStatement(
            'INSERT INTO idempotency_keys (shop_id, scope, key, response, created_at) VALUES (?, ?, ?, ?::jsonb, ?)',
            [$shopId, $scope, $key, Rows::json($response), Rows::stamp($now)],
        );
    }
}
