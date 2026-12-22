<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Kernel\Money\Money;

/** Stock of one category (null: products without one): lines, units on hand (negative counts as 0), cost value. */
final readonly class CategoryStock
{
    public function __construct(public ?string $categoryId, public int $lines, public int $onHand, public ?Money $value)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(bool $showCost): array
    {
        return ['category_id' => $this->categoryId, 'lines' => $this->lines, 'on_hand' => $this->onHand, 'value' => $showCost ? $this->value?->toArray() : null];
    }
}
