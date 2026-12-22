<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Event\DomainEvent;

/** An event about one shop: the shop is its subject. */
abstract readonly class ShopEvent implements DomainEvent
{
    public function __construct(public string $shopId)
    {
    }

    public function subject(): string
    {
        return $this->shopId;
    }

    public function shopId(): string
    {
        return $this->shopId;
    }
}
