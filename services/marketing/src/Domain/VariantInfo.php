<?php

declare(strict_types=1);

namespace Gnango\Marketing\Domain;

use Gnango\Kernel\Money\Money;

final readonly class VariantInfo
{
    /**
     * @param list<string> $attributes
     * @param list<Money>  $prices
     */
    public function __construct(public string $sku, public array $attributes, public array $prices, public ?string $name = null)
    {
    }

    public function price(?string $currency): ?Money
    {
        foreach ($this->prices as $price) {
            if ($currency === null || $price->currency->value === $currency) {
                return $price;
            }
        }

        return null;
    }
}
