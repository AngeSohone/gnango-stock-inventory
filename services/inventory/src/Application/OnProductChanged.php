<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Inventory\Domain\VariantRef;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Messaging\AsEventHandler;

/**
 * catalog created, changed or archived a product: inventory remembers its variants (label, minimum level, category, whether they
 * are still sold) and refreshes the stock lines it already has, which may raise a low-stock alert.
 */
#[AsEventHandler('catalog.product.created.v1')]
#[AsEventHandler('catalog.product.updated.v1')]
#[AsEventHandler('catalog.product.archived.v1')]
final readonly class OnProductChanged
{
    public function __construct(private VariantRefRepository $variants, private StockRepository $stock, private EventBus $events)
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
        if (is_array($data['variant_ids'] ?? null) && !is_array($data['variants'] ?? null)) {
            $this->archive($shop, $data['variant_ids']);

            return;
        }
        if (!is_string($data['product_id'] ?? null) || !is_string($data['name'] ?? null) || !is_array($data['variants'] ?? null)) {
            throw new InvalidValue('a catalog.product event without product_id, name and variants');
        }
        $category = is_string($data['category_id'] ?? null) ? $data['category_id'] : null;
        $productActive = ($data['active'] ?? true) !== false;
        foreach ($data['variants'] as $variant) {
            $id = is_array($variant) ? ($variant['variant_id'] ?? $variant['id'] ?? null) : null;
            if (!is_string($id)) {
                throw new InvalidValue('a variant needs an id');
            }
            $label = self::label($data['name'], $variant);
            $min = is_int($variant['min_stock'] ?? null) ? max(0, $variant['min_stock']) : 0;
            $this->variants->save(new VariantRef($id, $shop, $data['product_id'], $label, $min, $productActive && ($variant['active'] ?? true) !== false, $category));
            foreach ($this->stock->forVariant($shop, $id) as $item) {
                $item->refresh($label, $min, $category);
                $this->stock->save($item);
                $this->events->publish($item->pullEvents());
            }
        }
    }

    /** @param array<mixed> $variantIds */
    private function archive(string $shop, array $variantIds): void
    {
        foreach ($variantIds as $id) {
            $ref = is_string($id) ? $this->variants->find($shop, $id) : null;
            if ($ref !== null) {
                $this->variants->save(new VariantRef($ref->variantId, $ref->shopId, $ref->productId, $ref->label, $ref->minStock, false, $ref->categoryId));
            }
        }
    }

    /** @param array<mixed> $variant */
    private static function label(string $product, array $variant): string
    {
        $attributes = is_array($variant['attributes'] ?? null) ? array_values(array_filter($variant['attributes'], 'is_string')) : [];
        $title = is_string($variant['title'] ?? null) ? trim($variant['title']) : '';
        $suffix = $attributes !== [] ? implode(' / ', $attributes) : $title;

        return mb_substr($suffix === '' ? $product : "{$product} - {$suffix}", 0, 250);
    }
}
