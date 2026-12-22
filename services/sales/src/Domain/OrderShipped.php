<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Event\DomainEvent;

final readonly class OrderShipped implements DomainEvent
{
    public function __construct(public string $orderId, public string $shopId, public string $number, public string $carrier, public string $trackingCode, public ?string $trackingUrl)
    {
    }

    public function type(): string
    {
        return 'sales.order.shipped.v1';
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
        return ['order_id' => $this->orderId, 'number' => $this->number, 'carrier' => $this->carrier, 'tracking_code' => $this->trackingCode, 'tracking_url' => $this->trackingUrl];
    }
}
