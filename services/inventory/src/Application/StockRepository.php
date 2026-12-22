<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Inventory\Domain\Location;
use Gnango\Inventory\Domain\StockItem;
use Gnango\Inventory\Domain\StockMovement;

/**
 * Stock lines, locations and the journal. Every method takes the shop first (row-level security is the other guard).
 * A category filter is a category id, `StockRepository::UNCATEGORIZED` (products without one), or null (all).
 */
interface StockRepository
{
    public const UNCATEGORIZED = 'none';

    public function defaultLocation(string $shopId): ?Location;

    public function location(string $shopId, string $id): ?Location;

    public function addLocation(Location $location): void;

    /** @return list<Location> */
    public function locations(string $shopId): array;

    /** `$lock` holds the row until the end of the transaction, so two movements of one item never interleave. */
    public function item(string $shopId, string $variantId, string $locationId, bool $lock = false): ?StockItem;

    /** @return list<StockItem> every location */
    public function forVariant(string $shopId, string $variantId): array;

    /** Inserts or updates the item. */
    public function save(StockItem $item): void;

    public function addMovement(StockMovement $movement): void;

    /**
     * @param ?list<string> $variantIds
     *
     * @return list<StockItem> by id
     */
    public function search(string $shopId, ?string $locationId, bool $lowOnly, ?array $variantIds, ?string $after, int $limit, ?string $category = null): array;

    /** @return list<CategoryStock> */
    public function byCategory(string $shopId, ?string $locationId, bool $lowOnly): array;

    /** @return list<LocationValue> */
    public function byLocation(string $shopId): array;

    /** @return list<StockItem> every stock line of a location (a count's snapshot) */
    public function atLocation(string $shopId, string $locationId, ?string $category = null): array;

    /** @return list<StockMovement> newest first */
    public function movements(string $shopId, ?string $variantId, ?string $after, int $limit): array;

    public function hasMovements(string $shopId, string $variantId): bool;

    /** @return list<Provenance> supply receptions of the variant (all locations) per provider, most recent first */
    public function provenance(string $shopId, string $variantId): array;
}
