<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Messaging\AsEventHandler;
use Gnango\Kernel\Money\Currency;

/** account.shop.created/updated.v1 → name and currency; account.subscription.changed.v1 → plan features. */
#[AsEventHandler('account.shop.created.v1')]
#[AsEventHandler('account.shop.updated.v1')]
#[AsEventHandler('account.subscription.changed.v1')]
final readonly class OnShopChanged
{
    public function __construct(private ShopRepository $shops)
    {
    }

    /** @param array<string, mixed> $envelope */
    public function __invoke(array $envelope): void
    {
        $data = $envelope['data'] ?? null;
        $shopId = $data['shop_id'] ?? $envelope['shopid'] ?? null;
        if (!is_array($data) || !is_string($shopId)) {
            throw new InvalidValue('an account event without shop_id');
        }
        $shop = $this->shops->lock($shopId);
        if (($envelope['type'] ?? '') === 'account.subscription.changed.v1') {
            $shop->features = array_values(array_filter(is_array($data['features'] ?? null) ? $data['features'] : [], 'is_string'));
        } else {
            if (is_string($data['name'] ?? null)) {
                $shop->name = $data['name'];
            }
            if (is_string($data['currency'] ?? null) && Currency::tryFrom($data['currency']) !== null) {
                $shop->currency = $data['currency'];
            }
        }
        $this->shops->save($shop);
    }
}
