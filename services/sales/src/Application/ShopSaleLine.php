<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Money\Money;

/** A line of a sale taken in the shop: a variant, a quantity, and a negotiated price (null: the catalogue price). */
final readonly class ShopSaleLine
{
    public function __construct(public string $variantId, public int $quantity, public ?Money $unitPrice = null)
    {
    }
}
