<?php

declare(strict_types=1);

namespace Gnango\Inventory\Domain;

use Gnango\Kernel\Money\Money;

/** Goods received on one line, with their landed unit cost (price plus the line's share of fees and discount). */
final readonly class Reception
{
    public function __construct(public SupplyLine $line, public int $quantity, public Money $landedUnitCost)
    {
    }
}
