<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Money\Money;

final readonly class StorefrontVariant
{
    /** @param ?Money $compareAt the price before the sale, when one is running */
    public function __construct(public string $variantId, public string $label, public ?Money $price, public bool $available, public ?Money $compareAt = null)
    {
    }
}
