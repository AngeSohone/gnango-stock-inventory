<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Event\DomainEvent;

final readonly class OrderCreated implements DomainEvent
{
    public function __construct(public string $orderId, public string $shopId, public string $number, public string $channel, public int $total, public string $currency)
    {
    }

    public function type(): string
    {
        return 'sales.order.created.v1';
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
        return ['order_id' => $this->orderId, 'number' => $this->number, 'channel' => $this->channel, 'total' => ['amount' => $this->total, 'currency' => $this->currency]];
    }
}
