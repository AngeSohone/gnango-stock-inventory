<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Gnango\Sales\Application\ShopRepository;
use Gnango\Sales\Domain\ShopProfile;

final class InMemoryShopRepository implements ShopRepository
{
    /** @var array<string, ShopProfile> */
    private array $shops = [];

    public function lock(string $shopId): ShopProfile
    {
        return $this->shops[$shopId] ??= new ShopProfile($shopId);
    }

    public function get(string $shopId): ?ShopProfile
    {
        return $this->shops[$shopId] ?? null;
    }

    public function bySlug(string $slug): ?ShopProfile
    {
        foreach ($this->shops as $shop) {
            if ($shop->slug === $slug) {
                return $shop;
            }
        }

        return null;
    }

    public function save(ShopProfile $shop): void
    {
        $this->shops[$shop->shopId] = $shop;
    }
}
