<?php

declare(strict_types=1);

namespace Gnango\Catalog\Domain;

use Gnango\Kernel\Id\Ids;
use Gnango\Kernel\Money\Money;

/** One thing that is sold: a size, a colour. Prices per currency; the purchase cost is a projection kept from inventory. */
final class Variant
{
    /**
     * @param array<string, Money>  $prices     by currency code
     * @param array<string, string> $attributes
     */
    public function __construct(
        public readonly string $id,
        public Sku $sku,
        public readonly array $prices,
        public readonly array $attributes = [],
        public readonly ?Barcode $barcode = null,
        public readonly ?QrCode $qrCode = null,
        public readonly int $minStock = 0,
        public readonly bool $active = true,
        public ?Money $costPrice = null,
        public readonly ?string $title = null,
    ) {
    }

    public static function build(VariantSpec $spec, string $productName, ?string $id = null): self
    {
        if ($spec->prices === []) {
            throw new CatalogError('a variant needs at least one sale price', 'PRICE_REQUIRED', 'prices');
        }
        $prices = [];
        foreach ($spec->prices as $price) {
            if (isset($prices[$price->currency->value])) {
                throw new CatalogError("two prices in {$price->currency->value}", 'DUPLICATE_PRICE', 'prices');
            }
            $prices[$price->currency->value] = $price;
        }
        if ($spec->minStock < 0) {
            throw new CatalogError('minimum stock cannot be negative', 'INVALID_MIN_STOCK', 'min_stock');
        }
        $attributes = [];
        foreach ($spec->attributes as $key => $value) {
            $attributes[mb_strtolower((string) Text::clean((string) $key, 'attribute', 40, true))] = Text::clean($value, 'attribute value', 80) ?? '';
        }

        return new self(
            $id ?? Ids::new(),
            $spec->sku !== null && trim($spec->sku) !== '' ? new Sku($spec->sku) : Sku::generate($productName),
            $prices,
            $attributes,
            $spec->barcode !== null && trim($spec->barcode) !== '' ? new Barcode($spec->barcode) : null,
            $spec->qrCode !== null && trim($spec->qrCode) !== '' ? new QrCode($spec->qrCode) : null,
            $spec->minStock,
            $spec->active,
            null,
            Text::clean($spec->title, 'title', 80),
        );
    }

    /**
     * What events carry. `id`, `name` and `price` are what consumers written before variants had several prices read.
     *
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        $prices = array_values(array_map(static fn (Money $p): array => $p->toArray(), $this->prices));

        return [
            'variant_id' => $this->id,
            'id' => $this->id,
            'sku' => $this->sku->value,
            'barcode' => $this->barcode?->value,
            'qr_code' => $this->qrCode?->value,
            'attributes' => $this->attributes === [] ? new \stdClass() : $this->attributes,
            'title' => $this->title,
            'name' => $this->title,
            'prices' => $prices,
            'price' => $prices[0],
            'min_stock' => $this->minStock,
            'active' => $this->active,
        ];
    }

    /** @return array<string, mixed> */
    public function toArray(bool $showCost): array
    {
        return [
            'id' => $this->id,
            'sku' => $this->sku->value,
            'barcode' => $this->barcode?->value,
            'qr_code' => $this->qrCode?->value,
            'attributes' => $this->attributes === [] ? new \stdClass() : $this->attributes,
            'title' => $this->title,
            'prices' => array_values(array_map(static fn (Money $p): array => $p->toArray(), $this->prices)),
            'min_stock' => $this->minStock,
            'active' => $this->active,
            'cost_price' => $showCost ? $this->costPrice?->toArray() : null,
        ];
    }
}
