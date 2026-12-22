<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

use Gnango\Account\Domain\Shop;

interface ShopRepository
{
    public function add(Shop $shop): void;

    public function get(string $id): ?Shop;
}
