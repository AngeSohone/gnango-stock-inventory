<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Event\DomainEvent;

final readonly class OrderCancelled implements DomainEvent
{
    public function __construct(public string $orderId, public string $shopId)
    {
    }

    public function type(): string
    {
        return 'sales.order.cancelled.v1';
    }

    public function subject(): string
    {
        return $this->orderId;
    }

    public function shopId(): string
    {
        return $this->shopId;
    }

    public function data(): array
    {
        return ['order_id' => $this->orderId];
    }
}
