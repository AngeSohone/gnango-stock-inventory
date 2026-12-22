<?php

declare(strict_types=1);

namespace Gnango\Inventory\Domain;

use Gnango\Kernel\Event\DomainEvent;
use Gnango\Kernel\Event\Versioned;
use Gnango\Kernel\Money\Money;

/** The level of a stock line moved (or is announced again): `avg_cost` is what catalog shows the owner as the purchase price. */
final readonly class StockChanged implements DomainEvent, Versioned
{
    public function __construct(
        public string $itemId,
        public string $shopId,
        public int $version,
        public string $variantId,
        public string $locationId,
        public int $delta,
        public string $reason,
        public int $onHand,
        public int $reserved,
        public ?Money $avgCost,
        public ?string $reference = null,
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

    public function aggregateVersion(): int
    {
        return $this->version;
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
            'avg_cost' => $this->avgCost?->toArray(),
            'reference' => $this->reference,
        ];
    }
}
