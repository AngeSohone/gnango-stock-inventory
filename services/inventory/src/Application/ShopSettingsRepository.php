<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Inventory\Domain\ShopSettings;

interface ShopSettingsRepository
{
    public function get(string $shopId): ?ShopSettings;

    /** Creates or replaces the shop's settings. */
    public function save(ShopSettings $settings): void;
}
