<?php

declare(strict_types=1);

namespace Gnango\Catalog\Infrastructure;

use Gnango\Catalog\Application\ShopSettingsRepository;

final class InMemoryShopSettingsRepository implements ShopSettingsRepository
{
    /** @var array<string, array{name: string, currency: string}> */
    private array $settings = [];

    public function save(string $shopId, string $name, string $currency, ?string $taxRate = null): void
    {
        $this->settings[$shopId] = ['name' => $name, 'currency' => $currency];
    }

    public function get(string $shopId): ?array
    {
        return $this->settings[$shopId] ?? null;
    }
}
