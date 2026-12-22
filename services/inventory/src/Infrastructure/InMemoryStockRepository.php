<?php

declare(strict_types=1);

namespace Gnango\Inventory\Infrastructure;

use Gnango\Inventory\Application\CategoryStock;
use Gnango\Inventory\Application\LocationValue;
use Gnango\Inventory\Application\Provenance;
use Gnango\Inventory\Application\StockRepository;
use Gnango\Inventory\Domain\Location;
use Gnango\Inventory\Domain\MovementReason;
use Gnango\Inventory\Domain\StockItem;
use Gnango\Inventory\Domain\StockMovement;
use Gnango\Kernel\Money\Money;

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

    public function locations(string $shopId): array
    {
        $mine = array_values(array_filter($this->locations, static fn (Location $l): bool => $l->shopId === $shopId));
        usort($mine, static fn (Location $a, Location $b): int => [!$a->isDefault, mb_strtolower($a->name), $a->id] <=> [!$b->isDefault, mb_strtolower($b->name), $b->id]);

        return $mine;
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

    public function forVariant(string $shopId, string $variantId): array
    {
        $found = array_values(array_filter($this->items, static fn (StockItem $i): bool => $i->shopId === $shopId && $i->variantId === $variantId));
        usort($found, static fn (StockItem $a, StockItem $b): int => $a->id <=> $b->id);

        return $found;
    }

    public function save(StockItem $item): void
    {
        $this->items[$item->id] = $item;
    }

    public function addMovement(StockMovement $movement): void
    {
        $this->movements[] = $movement;
    }

    public function search(string $shopId, ?string $locationId, bool $lowOnly, ?array $variantIds, ?string $after, int $limit, ?string $category = null): array
    {
        $found = array_values(array_filter($this->items, fn (StockItem $i): bool => $i->shopId === $shopId
            && ($locationId === null || $i->locationId === $locationId)
            && (!$lowOnly || $this->low($i))
            && ($variantIds === null || in_array($i->variantId, $variantIds, true))
            && ($after === null || $i->id > $after)
            && $this->inCategory($i, $category)));
        usort($found, static fn (StockItem $a, StockItem $b): int => $a->id <=> $b->id);

        return array_slice($found, 0, $limit);
    }

    public function byCategory(string $shopId, ?string $locationId, bool $lowOnly): array
    {
        $groups = [];
        foreach ($this->items as $item) {
            if ($item->shopId !== $shopId || ($locationId !== null && $item->locationId !== $locationId) || ($lowOnly && !$this->low($item))) {
                continue;
            }
            $key = $item->categoryId() ?? '';
            $groups[$key] ??= ['lines' => 0, 'on_hand' => 0, 'value' => null, 'currency' => null];
            ++$groups[$key]['lines'];
            $groups[$key]['on_hand'] += max($item->onHand(), 0);
            $cost = $item->avgCost();
            if ($cost !== null) {
                $groups[$key]['value'] = ($groups[$key]['value'] ?? 0) + max($item->onHand(), 0) * $cost->amount;
                $groups[$key]['currency'] = $cost->currency;
            }
        }
        $out = [];
        foreach ($groups as $key => $g) {
            $out[] = new CategoryStock($key === '' ? null : (string) $key, $g['lines'], $g['on_hand'], $g['value'] === null ? null : new Money($g['value'], $g['currency']));
        }

        return $out;
    }

    public function byLocation(string $shopId): array
    {
        $groups = [];
        foreach ($this->items as $item) {
            if ($item->shopId !== $shopId) {
                continue;
            }
            $key = $item->locationId;
            $groups[$key] ??= ['lines' => 0, 'on_hand' => 0, 'reserved' => 0, 'value' => null, 'currency' => null];
            ++$groups[$key]['lines'];
            $groups[$key]['on_hand'] += max($item->onHand(), 0);
            $groups[$key]['reserved'] += $item->reserved();
            $cost = $item->avgCost();
            if ($cost !== null) {
                $groups[$key]['value'] = ($groups[$key]['value'] ?? 0) + max($item->onHand(), 0) * $cost->amount;
                $groups[$key]['currency'] = $cost->currency;
            }
        }
        ksort($groups);
        $out = [];
        foreach ($groups as $key => $g) {
            $out[] = new LocationValue((string) $key, $g['lines'], $g['on_hand'], $g['reserved'], $g['value'] === null ? null : new Money($g['value'], $g['currency']));
        }

        return $out;
    }

    public function atLocation(string $shopId, string $locationId, ?string $category = null): array
    {
        $found = array_values(array_filter($this->items, fn (StockItem $i): bool => $i->shopId === $shopId && $i->locationId === $locationId && $this->inCategory($i, $category)));
        usort($found, static fn (StockItem $a, StockItem $b): int => $a->id <=> $b->id);

        return $found;
    }

    public function movements(string $shopId, ?string $variantId, ?string $after, int $limit): array
    {
        $found = array_values(array_filter($this->movements, static fn (StockMovement $m): bool => $m->shopId === $shopId
            && ($variantId === null || $m->variantId === $variantId)
            && ($after === null || $m->id < $after)));
        usort($found, static fn (StockMovement $a, StockMovement $b): int => $b->id <=> $a->id);

        return array_slice($found, 0, $limit);
    }

    public function hasMovements(string $shopId, string $variantId): bool
    {
        foreach ($this->movements as $m) {
            if ($m->shopId === $shopId && $m->variantId === $variantId) {
                return true;
            }
        }

        return false;
    }

    public function provenance(string $shopId, string $variantId): array
    {
        $groups = [];
        foreach ($this->movements as $m) {
            if ($m->shopId !== $shopId || $m->variantId !== $variantId || $m->reason !== MovementReason::SUPPLY) {
                continue;
            }
            $key = $m->providerId ?? '';
            $groups[$key][] = $m;
        }
        $out = [];
        foreach ($groups as $key => $moves) {
            usort($moves, static fn (StockMovement $a, StockMovement $b): int => [$a->occurredAt, $a->id] <=> [$b->occurredAt, $b->id]);
            $last = $moves[array_key_last($moves)];
            $out[] = new Provenance($key === '' ? null : (string) $key, array_sum(array_map(static fn (StockMovement $m): int => $m->quantity, $moves)), count($moves), $moves[0]->occurredAt, $last->occurredAt, $last->unitCost);
        }
        usort($out, static fn (Provenance $a, Provenance $b): int => $b->lastReceivedAt <=> $a->lastReceivedAt);

        return $out;
    }

    private function low(StockItem $i): bool
    {
        return $i->minLevel() > 0 && $i->onHand() - $i->reserved() <= $i->minLevel();
    }

    private function inCategory(StockItem $i, ?string $category): bool
    {
        return match ($category) {
            null => true,
            self::UNCATEGORIZED => $i->categoryId() === null,
            default => $i->categoryId() === $category,
        };
    }
}
