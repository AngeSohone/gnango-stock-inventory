<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Gnango\Sales\Application\VariantRefRepository;

final class InMemoryVariantRefRepository implements VariantRefRepository
{
    /** @var array<string, array{shop: string, product_id: string, product_name: string, sku: string, label: string, price_amount: int, price_currency: string}> */
    private array $refs = [];

    public function save(string $shopId, string $variantId, string $productId, string $productName, string $sku, string $label, int $priceAmount, string $priceCurrency): void
    {
        $this->refs[$variantId] = ['shop' => $shopId, 'product_id' => $productId, 'product_name' => $productName, 'sku' => $sku, 'label' => $label, 'price_amount' => $priceAmount, 'price_currency' => $priceCurrency];
    }

    public function products(string $shopId, int $limit): array
    {
        $products = [];
        foreach ($this->refs as $ref) {
            if ($ref['shop'] === $shopId) {
                $products[$ref['product_id']] = $ref['product_name'];
            }
        }

        return array_slice($products, 0, $limit, true);
    }

    public function find(string $shopId, string $variantId): ?array
    {
        $ref = $this->refs[$variantId] ?? null;

        return $ref !== null && $ref['shop'] === $shopId
            ? ['product_id' => $ref['product_id'], 'product_name' => $ref['product_name'], 'sku' => $ref['sku'], 'label' => $ref['label'], 'price_amount' => $ref['price_amount'], 'price_currency' => $ref['price_currency']]
            : null;
    }
}
