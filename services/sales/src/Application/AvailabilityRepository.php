<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

/** Units available per variant and location, from inventory.stock.changed.v1: a hint for the pages (inventory's hold is what counts). */
interface AvailabilityRepository
{
    public function set(string $shopId, string $variantId, string $locationId, int $available, int $version): void;

    /**
     * @param list<string> $variantIds
     *
     * @return array<string, int> units available per variant, every location together
     */
    public function available(string $shopId, array $variantIds): array;
}
