<?php

declare(strict_types=1);

namespace Gnango\Inventory\Infrastructure;

use Gnango\Inventory\Application\SupplyRepository;
use Gnango\Inventory\Domain\Supply;
use Gnango\Inventory\Domain\SupplyStatus;

final class InMemorySupplyRepository implements SupplyRepository
{
    /** @var array<string, Supply> */
    private array $supplies = [];

    public function get(string $shopId, string $id, bool $lock = false): ?Supply
    {
        $supply = $this->supplies[$id] ?? null;

        return $supply !== null && $supply->shopId === $shopId ? $supply : null;
    }

    public function add(Supply $supply): void
    {
        $this->supplies[$supply->id] = $supply;
    }

    public function update(Supply $supply): void
    {
        $this->supplies[$supply->id] = $supply;
    }

    public function search(string $shopId, ?SupplyStatus $status, ?string $providerId, ?string $after, int $limit): array
    {
        $found = array_values(array_filter($this->supplies, static fn (Supply $s): bool => $s->shopId === $shopId
            && ($status === null || $s->status() === $status)
            && ($providerId === null || $s->providerId() === $providerId)
            && ($after === null || $s->id < $after)));
        usort($found, static fn (Supply $a, Supply $b): int => $b->id <=> $a->id);

        return array_slice($found, 0, $limit);
    }

    public function receivedBetween(string $shopId, \DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        return array_values(array_filter($this->supplies, static fn (Supply $s): bool => $s->shopId === $shopId && $s->receivedAt() !== null && $s->receivedAt() >= $start && $s->receivedAt() < $end));
    }
}
