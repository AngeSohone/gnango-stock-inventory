<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

/**
 * Remembers the answer of an operation under the caller's `Idempotency-Key`, so a client that replays a request (offline, a second click)
 * gets the same answer and nothing happens twice. Used inside the operation's own transaction: two requests with the same key at once
 * are serialised by the primary key.
 */
interface IdempotencyStore
{
    /** @return ?array<string, mixed> the stored answer */
    public function find(string $shopId, string $scope, string $key): ?array;

    /** @param array<string, mixed> $response */
    public function remember(string $shopId, string $scope, string $key, array $response, \DateTimeImmutable $now): void;
}
