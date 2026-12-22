<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

interface VariantRefRepository
{
    public function save(string $shopId, string $variantId, string $productId, string $sku, string $label): void;

    /** @return array{sku: string, label: string, product_id: string}|null */
    public function find(string $shopId, string $variantId): ?array;
}
