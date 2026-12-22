<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Money\Money;
use Gnango\Sales\Domain\OrderLine;
use Gnango\Sales\Domain\ShopProfile;

/** Turns what the seller or customer picked (variant, quantity) into lines at the catalog's price and the shop's VAT. */
final readonly class LineBuilder
{
    public function __construct(private VariantRefRepository $variants)
    {
    }

    /**
     * @param list<array{variant_id: string, quantity: int}> $items
     *
     * @return list<OrderLine>
     */
    public function build(ShopProfile $shop, array $items): array
    {
        $lines = [];
        foreach ($items as $item) {
            $ref = $this->variants->find($shop->shopId, $item['variant_id']) ?? throw new NotFound('variant '.$item['variant_id'].' not found');
            $lines[] = new OrderLine($item['variant_id'], $ref['sku'], $ref['label'], $item['quantity'], Money::of($ref['price_amount'], $ref['price_currency']), $shop->taxBp, $ref['product_id']);
        }

        return $lines;
    }
}
