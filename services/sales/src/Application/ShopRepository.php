<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Sales\Domain\ShopProfile;

/** What sales knows of each shop, from account events. */
interface ShopRepository
{
    /** The shop's row, created empty if unknown, locked until the transaction ends (concurrent events). */
    public function lock(string $shopId): ShopProfile;

    public function get(string $shopId): ?ShopProfile;

    /** The shop that has this subdomain. Needs a system unit of work (shops are tenant-scoped). */
    public function bySlug(string $slug): ?ShopProfile;

    public function save(ShopProfile $shop): void;
}
