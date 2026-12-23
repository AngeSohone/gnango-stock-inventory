<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;

/** A variant as the catalogue announced it: sku, attributes, a title chosen by the shop, a price per currency. */
final readonly class VariantInfo
{
    /**
     * @param array<string, string> $attributes
     * @param list<Money>           $prices
     */
    public function __construct(public string $sku, public array $attributes, public array $prices, public ?string $title = null)
    {
    }

    public function price(?Currency $currency): ?Money
    {
        foreach ($this->prices as $price) {
            if ($price->currency === $currency) {
                return $price;
            }
        }

        return null;
    }

    /** What the customer reads: the title the shop chose, else the attributes. */
    public function label(): string
    {
        return $this->title !== null && $this->title !== '' ? $this->title : implode(' / ', array_filter($this->attributes, static fn (string $v): bool => $v !== ''));
    }
}
