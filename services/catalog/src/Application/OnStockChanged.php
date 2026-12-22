<?php

declare(strict_types=1);

namespace Gnango\Catalog\Application;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Messaging\AsEventHandler;
use Gnango\Kernel\Money\Money;

/** inventory.stock.changed.v1 carries the variant's weighted-average cost: catalog keeps it on the variant, for the owner's eyes. */
#[AsEventHandler('inventory.stock.changed.v1')]
final readonly class OnStockChanged
{
    public function __construct(private ProductRepository $products)
    {
    }

    /** @param array<string, mixed> $envelope */
    public function __invoke(array $envelope): void
    {
        $data = $envelope['data'] ?? null;
        $shop = $envelope['shopid'] ?? null;
        if (!is_array($data) || !is_string($data['variant_id'] ?? null) || !is_string($shop)) {
            throw new InvalidValue('inventory.stock.changed.v1 without variant_id and shop');
        }
        $cost = $data['avg_cost'] ?? null;
        if (!is_array($cost) || !is_int($cost['amount'] ?? null) || !is_string($cost['currency'] ?? null)) {
            return; // no cost known yet: nothing to keep
        }
        $product = $this->products->byVariant($shop, $data['variant_id']);
        if ($product !== null && $product->recordCost($data['variant_id'], Money::of($cost['amount'], $cost['currency']))) {
            // the cost is a projection: it does not change the product's version, and nothing is announced
            $this->products->saveCosts($product);
        }
    }
}
