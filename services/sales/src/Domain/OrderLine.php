<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Money\Money;

final readonly class OrderLine
{
    public function __construct(public string $variantId, public string $sku, public string $label, public int $quantity, public Money $unitPrice)
    {
    }

    public function total(): Money
    {
        return $this->unitPrice->times($this->quantity);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'variant_id' => $this->variantId,
            'sku' => $this->sku,
            'label' => $this->label,
            'quantity' => $this->quantity,
            'unit_price' => $this->unitPrice->toArray(),
            'total' => $this->total()->toArray(),
        ];
    }
}
