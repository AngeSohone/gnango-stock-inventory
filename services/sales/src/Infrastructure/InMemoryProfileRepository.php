<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Gnango\Kernel\Money\Currency;
use Gnango\Sales\Application\ProfileRepository;
use Gnango\Sales\Domain\ShopProfile;

final class InMemoryProfileRepository implements ProfileRepository
{
    /** @var array<string, ShopProfile> */
    private array $profiles = [];

    public function save(string $shopId, string $name, string $currency): void
    {
        $old = $this->profiles[$shopId] ?? null;
        $this->profiles[$shopId] = $old === null ? new ShopProfile($shopId, $name, Currency::from($currency)) : $old->withNameAndCurrency($name, Currency::from($currency));
    }

    public function get(string $shopId): ?ShopProfile
    {
        return $this->profiles[$shopId] ?? null;
    }

    public function updateBilling(ShopProfile $profile): void
    {
        $this->profiles[$profile->shopId] = $profile;
    }

    public function updateSettings(ShopProfile $profile): void
    {
        $this->profiles[$profile->shopId] = $profile;
    }

    public function updateFromAccount(ShopProfile $profile): void
    {
        $this->profiles[$profile->shopId] = $profile;
    }
}
