<?php

declare(strict_types=1);

namespace Gnango\Inventory\Domain;

use Gnango\Kernel\Event\DomainEvent;

final readonly class StockChanged implements DomainEvent
{
    public function __construct(
        public string $itemId,
        public string $shopId,
        public string $variantId,
        public string $locationId,
        public int $delta,
        public string $reason,
        public int $onHand,
        public int $reserved,
    ) {
    }

    public function type(): string
    {
        return 'inventory.stock.changed.v1';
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
        return [
            'variant_id' => $this->variantId,
            'location_id' => $this->locationId,
            'delta' => $this->delta,
            'reason' => $this->reason,
            'on_hand' => $this->onHand,
            'reserved' => $this->reserved,
            'available' => $this->onHand - $this->reserved,
        ];
    }
}
