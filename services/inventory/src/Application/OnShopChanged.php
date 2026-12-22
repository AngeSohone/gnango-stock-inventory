<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Inventory\Domain\ShopSettings;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Messaging\AsEventHandler;
use Gnango\Kernel\Money\Currency;

/** account opened a shop or changed it: inventory keeps its currency (supplies are recorded in it) and gives it its default location. */
#[AsEventHandler('account.shop.created.v1')]
#[AsEventHandler('account.shop.updated.v1')]
final readonly class OnShopChanged
{
    public function __construct(private ShopSettingsRepository $settings, private Warehouse $warehouse)
    {
    }

    /** @param array<string, mixed> $envelope */
    public function __invoke(array $envelope): void
    {
        $data = $envelope['data'] ?? null;
        $currency = is_array($data) && is_string($data['currency'] ?? null) ? Currency::tryFrom($data['currency']) : null;
        if (!is_array($data) || !is_string($data['shop_id'] ?? null) || $currency === null) {
            throw new InvalidValue('an account.shop event without shop_id and a supported currency');
        }
        $shop = $data['shop_id'];
        // allow_negative_stock is an owner's choice made elsewhere: a shop change must not reset it
        $this->settings->save(new ShopSettings($shop, $currency, $this->settings->get($shop)->allowNegativeStock ?? false));
        $this->warehouse->defaultLocation($shop);
    }
}
