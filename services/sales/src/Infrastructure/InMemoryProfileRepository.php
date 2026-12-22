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
        $this->profiles[$shopId] = new ShopProfile($shopId, $name, Currency::from($currency), $old->taxBp ?? 0, $old->deliveryFee ?? 0, $old?->freeDeliveryFrom, $old?->expressFee, $old?->paypal, $old?->bank);
    }

    public function get(string $shopId): ?ShopProfile
    {
        return $this->profiles[$shopId] ?? null;
    }

    public function updateSettings(ShopProfile $profile): void
    {
        $this->profiles[$profile->shopId] = $profile;
    }
}
