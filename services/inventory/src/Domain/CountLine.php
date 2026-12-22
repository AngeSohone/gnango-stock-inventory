<?php

declare(strict_types=1);

namespace Gnango\Inventory\Domain;

use Gnango\Kernel\Money\Money;

final class CountLine
{
    public function __construct(
        public readonly string $variantId,
        public readonly string $label,
        public readonly int $expected, // on hand when the count started
        public readonly ?Money $unitCost, // weighted-average cost then: values the difference
        public ?int $counted = null,
    ) {
    }

    public function difference(): ?int
    {
        return $this->counted === null ? null : $this->counted - $this->expected;
    }
}
