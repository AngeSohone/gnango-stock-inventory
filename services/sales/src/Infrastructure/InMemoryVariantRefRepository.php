<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Gnango\Sales\Application\VariantRefRepository;

final class InMemoryVariantRefRepository implements VariantRefRepository
{
    /** @var array<string, array{shop: string, sku: string, label: string, price_amount: int, price_currency: string}> */
    private array $refs = [];

    public function save(string $shopId, string $variantId, string $productId, string $sku, string $label, int $priceAmount, string $priceCurrency): void
    {
        $this->refs[$variantId] = ['shop' => $shopId, 'sku' => $sku, 'label' => $label, 'price_amount' => $priceAmount, 'price_currency' => $priceCurrency];
    }

    public function find(string $shopId, string $variantId): ?array
    {
        $ref = $this->refs[$variantId] ?? null;

        return $ref !== null && $ref['shop'] === $shopId
            ? ['sku' => $ref['sku'], 'label' => $ref['label'], 'price_amount' => $ref['price_amount'], 'price_currency' => $ref['price_currency']]
            : null;
    }
}
