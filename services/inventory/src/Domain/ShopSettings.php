<?php

declare(strict_types=1);

namespace Gnango\Inventory\Domain;

use Gnango\Kernel\Money\Currency;

final readonly class ShopSettings
{
    public function __construct(public string $shopId, public Currency $currency, public bool $allowNegativeStock = false)
    {
    }
}
