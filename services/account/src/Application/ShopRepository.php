<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

use Gnango\Account\Domain\Shop;

interface ShopRepository
{
    /** Writes a new shop with its members; an address already taken is `AlreadyExists` (`SLUG_TAKEN`). */
    public function add(Shop $shop): void;

    /** `$lock` holds the row until the end of the transaction. */
    public function get(string $id, bool $lock = false): ?Shop;

    /** Writes a shop that exists: profile, members and subscription. */
    public function update(Shop $shop): void;

    /** Shops are tenant-scoped: ask as the system, the address is unique across all of them. */
    public function slugTaken(string $slug, ?string $excluding = null): bool;

    /** @return list<Shop> the shops this user is a member of (active or not), asked as the system */
    public function forUser(string $userId): array;

    /** @return list<Shop> every shop, oldest first: platform reports, asked as the system */
    public function all(): array;
}
