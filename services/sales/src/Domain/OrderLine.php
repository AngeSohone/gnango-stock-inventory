<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;

/** One article of an order, with the label, price and VAT rate of the moment. */
final readonly class OrderLine
{
    public function __construct(
        public string $variantId,
        public ?string $productId,
        public string $label,
        public int $quantity,
        public Money $unitPrice,
        public int $taxBp = 0,
        public ?string $image = null,
    ) {
    }

    public function total(): Money
    {
        return $this->unitPrice->times($this->quantity);
    }

    /** The VAT inside this line's total. */
    public function tax(): Money
    {
        return new Money(Rate::vatIncluded($this->total()->amount, $this->taxBp), $this->unitPrice->currency);
    }

    /** @return array{variant_id: string, quantity: int} what an event carries of a line */
    public function asEvent(): array
    {
        return ['variant_id' => $this->variantId, 'quantity' => $this->quantity];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'variant_id' => $this->variantId,
            'product_id' => $this->productId,
            'label' => $this->label,
            'quantity' => $this->quantity,
            'unit_price' => $this->unitPrice->toArray(),
            'tax_bp' => $this->taxBp,
            'image' => $this->image,
        ];
    }

    /** @param array<string, mixed> $row */
    public static function fromArray(array $row): self
    {
        $price = is_array($row['unit_price'] ?? null) ? $row['unit_price'] : [];

        return new self(
            (string) ($row['variant_id'] ?? ''),
            is_string($row['product_id'] ?? null) ? $row['product_id'] : null,
            (string) ($row['label'] ?? ''),
            (int) ($row['quantity'] ?? 1),
            new Money((int) ($price['amount'] ?? 0), Currency::from((string) ($price['currency'] ?? 'XOF'))),
            (int) ($row['tax_bp'] ?? 0),
            is_string($row['image'] ?? null) ? $row['image'] : null,
        );
    }
}
