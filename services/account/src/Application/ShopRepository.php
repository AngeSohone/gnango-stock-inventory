<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

use Gnango\Account\Domain\Shop;

interface ShopRepository
{
    public function add(Shop $shop): void;

    /** `$lock` holds the row until the end of the transaction. */
    public function get(string $id, bool $lock = false): ?Shop;

    /** Writes the subscription of a shop that exists. */
    public function update(Shop $shop): void;
}
