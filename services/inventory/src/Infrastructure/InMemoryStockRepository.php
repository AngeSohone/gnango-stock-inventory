<?php

declare(strict_types=1);

namespace Gnango\Inventory\Infrastructure;

use Gnango\Inventory\Application\StockRepository;
use Gnango\Inventory\Domain\Location;
use Gnango\Inventory\Domain\StockItem;
use Gnango\Inventory\Domain\StockMovement;

/** Dev and tests. The Doctrine repository (PostgreSQL, row-level security) replaces it. */
final class InMemoryStockRepository implements StockRepository
{
    /** @var array<string, Location> */
    private array $locations = [];
    /** @var array<string, StockItem> */
    private array $items = [];
    /** @var list<StockMovement> */
    private array $movements = [];

    public function defaultLocation(string $shopId): ?Location
    {
        foreach ($this->locations as $location) {
            if ($location->shopId === $shopId && $location->isDefault) {
                return $location;
            }
        }

        return null;
    }

    public function location(string $shopId, string $id): ?Location
    {
        $location = $this->locations[$id] ?? null;

        return $location !== null && $location->shopId === $shopId ? $location : null;
    }

    public function addLocation(Location $location): void
    {
        $this->locations[$location->id] = $location;
    }

    public function item(string $shopId, string $variantId, string $locationId, bool $lock = false): ?StockItem
    {
        foreach ($this->items as $item) {
            if ($item->shopId === $shopId && $item->variantId === $variantId && $item->locationId === $locationId) {
                return $item;
            }
        }

        return null;
    }

    public function save(StockItem $item): void
    {
        $this->items[$item->id] = $item;
    }

    public function addMovement(StockMovement $movement): void
    {
        $this->movements[] = $movement;
    }

    public function items(string $shopId, int $limit): array
    {
        $mine = array_values(array_filter($this->items, static fn (StockItem $i): bool => $i->shopId === $shopId));
        usort($mine, static fn (StockItem $a, StockItem $b): int => $b->id <=> $a->id);

        return array_slice($mine, 0, $limit);
    }

    public function movements(string $shopId, string $variantId, int $limit): array
    {
        $mine = array_values(array_filter($this->movements, static fn (StockMovement $m): bool => $m->shopId === $shopId && $m->variantId === $variantId));
        usort($mine, static fn (StockMovement $a, StockMovement $b): int => $b->id <=> $a->id);

        return array_slice($mine, 0, $limit);
    }
}
