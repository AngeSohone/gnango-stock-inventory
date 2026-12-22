<?php

declare(strict_types=1);

namespace Gnango\Inventory\Domain;

use Gnango\Kernel\Money\Money;

final class SupplyLine
{
    public function __construct(
        public readonly string $id,
        public readonly string $variantId,
        public readonly string $label,
        public readonly int $quantityOrdered,
        public readonly Money $unitCost,
        public int $quantityReceived = 0,
        public int $quantityReturned = 0, // sent back to the provider (damaged, wrong item...)
    ) {
    }

    public function remaining(): int
    {
        return $this->quantityOrdered - $this->quantityReceived;
    }

    public function returnable(): int
    {
        return $this->quantityReceived - $this->quantityReturned;
    }

    public function value(): int
    {
        return $this->unitCost->amount * $this->quantityOrdered;
    }
}
