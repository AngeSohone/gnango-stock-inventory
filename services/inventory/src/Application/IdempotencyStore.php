<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

/**
 * Remembers the answer of a stock operation under the caller's `Idempotency-Key`, so an offline client that replays a request
 * gets the same answer and the stock moves once. Used inside the operation's own transaction: two requests with the same key
 * at once are serialised by the primary key.
 */
interface IdempotencyStore
{
    /** @return ?array<string, mixed> the stored answer */
    public function find(string $shopId, string $scope, string $key): ?array;

    /** @param array<string, mixed> $response */
    public function remember(string $shopId, string $scope, string $key, array $response, \DateTimeImmutable $now): void;
}
