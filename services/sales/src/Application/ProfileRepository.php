<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Sales\Domain\ShopProfile;

interface ProfileRepository
{
    /** From account: name and currency; the selling settings are kept. */
    public function save(string $shopId, string $name, string $currency): void;

    public function get(string $shopId): ?ShopProfile;

    /** Writes what the subscription says: provider accounts, plan features, blocked. */
    public function updateBilling(ShopProfile $profile): void;

    /** Writes the selling settings (VAT, delivery, PayPal, bank) of a shop that is known. */
    public function updateSettings(ShopProfile $profile): void;

    /** Writes what account announced: name, currency, selling settings and the version applied. */
    public function updateFromAccount(ShopProfile $profile): void;
}
