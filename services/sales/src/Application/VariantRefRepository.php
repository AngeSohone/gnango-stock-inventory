<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

interface VariantRefRepository
{
    public function save(string $shopId, string $variantId, string $productId, string $productName, string $sku, string $label, int $priceAmount, string $priceCurrency): void;

    /** @return array<string, string> the shop's products, id => name */
    public function products(string $shopId, int $limit): array;

    /** @return array{product_id: string, product_name: string, sku: string, label: string, price_amount: int, price_currency: string}|null */
    public function find(string $shopId, string $variantId): ?array;
}
