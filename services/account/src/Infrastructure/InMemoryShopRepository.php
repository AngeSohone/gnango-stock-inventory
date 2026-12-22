<?php

declare(strict_types=1);

namespace Gnango\Account\Infrastructure;

use Gnango\Account\Application\ShopRepository;
use Gnango\Account\Domain\Shop;

/** Dev and tests. The Doctrine repository (PostgreSQL, row-level security) replaces it. */
final class InMemoryShopRepository implements ShopRepository
{
    /** @var array<string, Shop> */
    private array $shops = [];

    public function add(Shop $shop): void
    {
        $this->shops[$shop->id] = $shop;
    }

    public function get(string $id, bool $lock = false): ?Shop
    {
        return $this->shops[$id] ?? null;
    }

    public function update(Shop $shop): void
    {
        $this->shops[$shop->id] = $shop;
    }
}
