<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Money\Money;

final readonly class OrderLine
{
    /** @param int $taxBp the VAT included in the price, in basis points (1800 = 18 %), as it was when the order was taken */
    public function __construct(public string $variantId, public string $sku, public string $label, public int $quantity, public Money $unitPrice, public int $taxBp = 0, public ?string $productId = null)
    {
    }

    public function total(): Money
    {
        return $this->unitPrice->times($this->quantity);
    }

    public function tax(): Money
    {
        return self::vatIncluded($this->total(), $this->taxBp);
    }

    /** The VAT inside a tax-inclusive amount (prices are shown with VAT): amount x rate / (100 + rate), half up. */
    public static function vatIncluded(Money $amount, int $taxBp): Money
    {
        if ($taxBp <= 0 || $amount->amount <= 0) {
            return new Money(0, $amount->currency);
        }
        $numerator = $amount->amount * $taxBp;
        $denominator = 10000 + $taxBp;

        return new Money(intdiv(2 * $numerator + $denominator, 2 * $denominator), $amount->currency);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'variant_id' => $this->variantId,
            'product_id' => $this->productId,
            'sku' => $this->sku,
            'label' => $this->label,
            'quantity' => $this->quantity,
            'unit_price' => $this->unitPrice->toArray(),
            'total' => $this->total()->toArray(),
            'tax' => $this->tax()->toArray(),
            'tax_rate' => $this->taxBp / 100,
        ];
    }
}
