<?php

declare(strict_types=1);

namespace Gnango\Inventory\Infrastructure;

use Gnango\Inventory\Application\CountRepository;
use Gnango\Inventory\Domain\CountStatus;
use Gnango\Inventory\Domain\StockCount;

final class InMemoryCountRepository implements CountRepository
{
    /** @var array<string, StockCount> */
    private array $counts = [];

    public function get(string $shopId, string $id, bool $lock = false): ?StockCount
    {
        $c = $this->counts[$id] ?? null;

        return $c !== null && $c->shopId === $shopId ? $c : null;
    }

    public function add(StockCount $count): void
    {
        $this->counts[$count->id] = $count;
    }

    public function update(StockCount $count): void
    {
        $this->counts[$count->id] = $count;
    }

    public function search(string $shopId, ?CountStatus $status, ?string $after, int $limit): array
    {
        $found = array_values(array_filter($this->counts, static fn (StockCount $c): bool => $c->shopId === $shopId && ($status === null || $c->status() === $status) && ($after === null || $c->id < $after)));
        usort($found, static fn (StockCount $a, StockCount $b): int => $b->id <=> $a->id);

        return array_slice($found, 0, $limit);
    }
}
