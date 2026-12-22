<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Inventory\Domain\Location;
use Gnango\Inventory\Domain\StockItem;
use Gnango\Inventory\Domain\StockMovement;

interface StockRepository
{
    public function defaultLocation(string $shopId): ?Location;

    public function location(string $shopId, string $id): ?Location;

    public function addLocation(Location $location): void;

    /** `$lock` holds the row until the end of the transaction, so two adjustments of one item never interleave. */
    public function item(string $shopId, string $variantId, string $locationId, bool $lock = false): ?StockItem;

    /** Inserts or updates the item. */
    public function save(StockItem $item): void;

    public function addMovement(StockMovement $movement): void;

    /** @return list<StockItem> newest first */
    public function items(string $shopId, int $limit): array;

    /** @return list<StockMovement> newest first */
    public function movements(string $shopId, string $variantId, int $limit): array;
}
