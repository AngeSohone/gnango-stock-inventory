<?php

declare(strict_types=1);

namespace Gnango\Inventory\Infrastructure;

use Gnango\Inventory\Application\IdempotencyStore;

final class InMemoryIdempotencyStore implements IdempotencyStore
{
    /** @var array<string, array<string, mixed>> */
    private array $answers = [];

    public function find(string $shopId, string $scope, string $key): ?array
    {
        return $this->answers["{$shopId}|{$scope}|{$key}"] ?? null;
    }

    public function remember(string $shopId, string $scope, string $key, array $response, \DateTimeImmutable $now): void
    {
        $this->answers["{$shopId}|{$scope}|{$key}"] = $response;
    }
}
