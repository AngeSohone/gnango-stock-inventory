<?php

declare(strict_types=1);

namespace Gnango\Inventory\Domain;

use Gnango\Kernel\Money\Money;

/** A stock line as the count starts. */
final readonly class CountSnapshot
{
    public function __construct(public string $variantId, public string $label, public int $onHand, public ?Money $unitCost)
    {
    }
}
