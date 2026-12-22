<?php

declare(strict_types=1);

namespace Gnango\Catalog\Application;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Messaging\AsEventHandler;

/** account opened a shop, or its owner renamed it or changed its currency: catalog keeps its currency. The delivery runs in one transaction scoped to that shop. */
#[AsEventHandler('account.shop.created.v1')]
#[AsEventHandler('account.shop.updated.v1')]
final readonly class OnShopCreated
{
    public function __construct(private ShopSettingsRepository $settings)
    {
    }

    /** @param array<string, mixed> $envelope */
    public function __invoke(array $envelope): void
    {
        $data = $envelope['data'] ?? null;
        if (!is_array($data) || !is_string($data['shop_id'] ?? null) || !is_string($data['name'] ?? null) || !is_string($data['currency'] ?? null)) {
            throw new InvalidValue('an account.shop event without shop_id, name and currency');
        }
        $this->settings->save($data['shop_id'], $data['name'], $data['currency']);
    }
}
