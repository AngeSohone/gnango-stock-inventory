<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

interface VariantRefRepository
{
    public function save(string $shopId, string $variantId, string $productId, string $sku, string $label, int $priceAmount, string $priceCurrency): void;

    /** @return array{sku: string, label: string, price_amount: int, price_currency: string}|null */
    public function find(string $shopId, string $variantId): ?array;
}
