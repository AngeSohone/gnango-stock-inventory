<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Doctrine\DBAL\Connection;
use Gnango\Sales\Application\IdempotencyStore;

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
        /** @var array<string, mixed> $response */
        $response = json_decode((string) $json, true, 64, \JSON_THROW_ON_ERROR);

        return $response;
    }

    public function remember(string $shopId, string $scope, string $key, array $response, \DateTimeImmutable $now): void
    {
        $this->connection->executeStatement(
            'INSERT INTO idempotency_keys (shop_id, scope, key, response, created_at) VALUES (?, ?, ?, ?::jsonb, ?)',
            [$shopId, $scope, $key, Rows::json($response), Rows::stamp($now)],
        );
    }
}
