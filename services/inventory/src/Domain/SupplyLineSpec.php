<?php

declare(strict_types=1);

namespace Gnango\Inventory\Domain;

use Gnango\Kernel\Money\Money;

final readonly class SupplyLineSpec
{
    public function __construct(public string $variantId, public int $quantity, public Money $unitCost, public string $label = '')
    {
    }
}
