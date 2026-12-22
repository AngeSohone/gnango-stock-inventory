<?php

declare(strict_types=1);

namespace Gnango\Catalog\Application;

interface ShopSettingsRepository
{
    /** Creates or updates the shop's settings (idempotent: the same event twice changes nothing). */
    public function save(string $shopId, string $name, string $currency, ?string $taxRate = null): void;

    /** @return array{name: string, currency: string}|null */
    public function get(string $shopId): ?array;
}
