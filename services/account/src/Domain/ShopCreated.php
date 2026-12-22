<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Event\DomainEvent;

final readonly class ShopCreated implements DomainEvent
{
    public function __construct(public string $shopId, public string $name, public string $currency)
    {
    }

    public function type(): string
    {
        return 'account.shop.created.v1';
    }

    public function subject(): string
    {
        return $this->shopId;
    }

    public function shopId(): string
    {
        return $this->shopId;
    }

    public function data(): array
    {
        return ['shop_id' => $this->shopId, 'name' => $this->name, 'currency' => $this->currency];
    }
}
