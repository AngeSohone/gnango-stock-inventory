<?php

declare(strict_types=1);

namespace Gnango\Inventory\Infrastructure;

use Gnango\Inventory\Application\ShopSettingsRepository;
use Gnango\Inventory\Domain\ShopSettings;

final class InMemoryShopSettingsRepository implements ShopSettingsRepository
{
    /** @var array<string, ShopSettings> */
    private array $settings = [];

    public function get(string $shopId): ?ShopSettings
    {
        return $this->settings[$shopId] ?? null;
    }

    public function save(ShopSettings $settings): void
    {
        $this->settings[$settings->shopId] = $settings;
    }
}
