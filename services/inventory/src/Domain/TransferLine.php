<?php

declare(strict_types=1);

namespace Gnango\Inventory\Domain;

use Gnango\Kernel\Money\Money;

final readonly class TransferLine
{
    /** @param ?Money $unitCost the source's average cost, carried to the destination */
    public function __construct(public string $variantId, public string $label, public int $quantity, public ?Money $unitCost = null)
    {
    }
}
