<?php

declare(strict_types=1);

namespace Gnango\Inventory\Domain;

use Gnango\Kernel\Event\DomainEvent;

final readonly class LowStockDetected implements DomainEvent
{
    public function __construct(public string $itemId, public string $shopId, public string $variantId, public string $locationId, public string $label, public int $available, public int $minLevel)
    {
    }

    public function type(): string
    {
        return 'inventory.stock.low.v1';
    }

    public function subject(): string
    {
        return $this->itemId;
    }

    public function shopId(): string
    {
        return $this->shopId;
    }

    public function data(): array
    {
        return ['variant_id' => $this->variantId, 'location_id' => $this->locationId, 'label' => $this->label, 'available' => $this->available, 'min_level' => $this->minLevel];
    }
}
