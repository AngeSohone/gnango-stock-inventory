<?php

declare(strict_types=1);

namespace Gnango\Inventory\Infrastructure;

use Gnango\Inventory\Application\VariantRefRepository;

final class InMemoryVariantRefRepository implements VariantRefRepository
{
    /** @var array<string, array{shop: string, sku: string, label: string, product_id: string}> */
    private array $refs = [];

    public function save(string $shopId, string $variantId, string $productId, string $sku, string $label): void
    {
        $this->refs[$variantId] = ['shop' => $shopId, 'sku' => $sku, 'label' => $label, 'product_id' => $productId];
    }

    public function find(string $shopId, string $variantId): ?array
    {
        $ref = $this->refs[$variantId] ?? null;

        return $ref !== null && $ref['shop'] === $shopId ? ['sku' => $ref['sku'], 'label' => $ref['label'], 'product_id' => $ref['product_id']] : null;
    }
}
