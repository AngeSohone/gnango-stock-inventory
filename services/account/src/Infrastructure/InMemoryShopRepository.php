<?php

declare(strict_types=1);

namespace Gnango\Account\Infrastructure;

use Gnango\Account\Application\ShopRepository;
use Gnango\Account\Domain\Shop;
use Gnango\Kernel\Error\AlreadyExists;

/** Dev and tests. The Doctrine repository (PostgreSQL, row-level security) replaces it. */
final class InMemoryShopRepository implements ShopRepository
{
    /** @var array<string, Shop> */
    private array $shops = [];

    public function add(Shop $shop): void
    {
        $this->guardSlug($shop);
        $this->shops[$shop->id] = $shop;
    }

    public function get(string $id, bool $lock = false): ?Shop
    {
        return $this->shops[$id] ?? null;
    }

    public function update(Shop $shop): void
    {
        $this->guardSlug($shop);
        $this->shops[$shop->id] = $shop;
    }

    public function slugTaken(string $slug, ?string $excluding = null): bool
    {
        foreach ($this->shops as $shop) {
            if ($shop->slug() === $slug && $shop->id !== $excluding) {
                return true;
            }
        }

        return false;
    }

    public function forUser(string $userId): array
    {
        return array_values(array_filter($this->shops, static fn (Shop $s): bool => $s->member($userId) !== null));
    }

    public function all(): array
    {
        return array_values($this->shops);
    }

    private function guardSlug(Shop $shop): void
    {
        if ($this->slugTaken($shop->slug(), $shop->id)) {
            throw new AlreadyExists('this address is already taken', 'SLUG_TAKEN');
        }
    }
}
