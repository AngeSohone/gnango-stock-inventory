<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Messaging\AsEventHandler;

/** catalog created a product: sales remembers its variants and prices, so they can be sold. */
#[AsEventHandler('catalog.product.created.v1')]
final readonly class OnProductCreated
{
    public function __construct(private VariantRefRepository $variants)
    {
    }

    /** @param array<string, mixed> $envelope */
    public function __invoke(array $envelope): void
    {
        $data = $envelope['data'] ?? null;
        if (!is_array($data) || !is_string($data['product_id'] ?? null) || !is_string($data['shop_id'] ?? null) || !is_string($data['name'] ?? null) || !is_array($data['variants'] ?? null)) {
            throw new InvalidValue('catalog.product.created.v1 without product_id, shop_id, name and variants');
        }
        foreach ($data['variants'] as $variant) {
            $price = is_array($variant) ? ($variant['price'] ?? null) : null;
            if (!is_array($variant) || !is_string($variant['id'] ?? null) || !is_string($variant['sku'] ?? null) || !is_array($price) || !is_int($price['amount'] ?? null) || !is_string($price['currency'] ?? null)) {
                throw new InvalidValue('a variant needs an id, a sku and a price');
            }
            $label = $data['name'].(is_string($variant['name'] ?? null) && $variant['name'] !== '' ? ' - '.$variant['name'] : '');
            $this->variants->save($data['shop_id'], $variant['id'], $data['product_id'], mb_substr($data['name'], 0, 200), $variant['sku'], mb_substr($label, 0, 250), $price['amount'], $price['currency']);
        }
    }
}
