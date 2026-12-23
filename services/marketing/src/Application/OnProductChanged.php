<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Messaging\AsEventHandler;
use Gnango\Kernel\Money\Money;
use Gnango\Marketing\Domain\ProductRef;
use Gnango\Marketing\Domain\VariantInfo;

/** catalog.product.created/updated/archived.v1 → what posts show. */
#[AsEventHandler('catalog.product.created.v1')]
#[AsEventHandler('catalog.product.updated.v1')]
#[AsEventHandler('catalog.product.archived.v1')]
final readonly class OnProductChanged
{
    public function __construct(private ProductRepository $products)
    {
    }

    /** @param array<string, mixed> $envelope */
    public function __invoke(array $envelope): void
    {
        $data = $envelope['data'] ?? null;
        if (!is_array($data) || !is_string($data['shop_id'] ?? null)) {
            throw new InvalidValue('a catalog.product event without shop_id');
        }
        $shop = $data['shop_id'];
        $productId = $data['product_id'] ?? $envelope['subject'] ?? null;
        if (!is_string($productId)) {
            throw new InvalidValue('a catalog.product event without product_id');
        }
        $version = (int) ($envelope['aggregateversion'] ?? 0);
        $known = $this->products->get($shop, $productId);
        if ($known !== null && $version > 0 && $known->version > $version) {
            return; // arrived late: a newer state is already projected
        }
        if (($envelope['type'] ?? '') === 'catalog.product.archived.v1') {
            if ($known !== null) {
                $known->active = false;
                $known->version = max($version, $known->version);
                $this->products->save($known);
            }

            return;
        }
        if (!is_string($data['name'] ?? null) || !is_array($data['variants'] ?? null)) {
            throw new InvalidValue('a catalog.product event without name and variants');
        }
        $variants = [];
        foreach ($data['variants'] as $v) {
            $id = is_array($v) ? ($v['variant_id'] ?? $v['id'] ?? null) : null;
            if (!is_string($id) || ($v['active'] ?? true) === false) { // a deactivated variant is not offered
                continue;
            }
            $prices = [];
            foreach (is_array($v['prices'] ?? null) ? $v['prices'] : [] as $price) {
                if (is_array($price) && is_int($price['amount'] ?? null) && is_string($price['currency'] ?? null)) {
                    $prices[] = Money::of($price['amount'], $price['currency']);
                }
            }
            $title = is_string($v['title'] ?? null) ? trim($v['title']) : '';
            $variants[$id] = new VariantInfo(is_string($v['sku'] ?? null) ? $v['sku'] : '', is_array($v['attributes'] ?? null) ? array_values(array_filter($v['attributes'], 'is_string')) : [], $prices, $title === '' ? null : $title);
        }
        $this->products->save(new ProductRef(
            $productId,
            $shop,
            $data['name'],
            is_string($data['description'] ?? null) ? $data['description'] : null,
            is_string($data['brand'] ?? null) ? $data['brand'] : null,
            array_values(array_filter(is_array($data['images'] ?? null) ? $data['images'] : [], 'is_string')),
            ($data['active'] ?? true) !== false,
            $variants,
            $version,
        ));
    }
}
