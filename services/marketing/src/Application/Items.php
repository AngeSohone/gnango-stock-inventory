<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

use Gnango\Marketing\Domain\Campaign;
use Gnango\Marketing\Domain\CampaignItem;
use Gnango\Marketing\Domain\ProductRef;
use Gnango\Marketing\Domain\ShopProfile;

/** What a post shows for a variant, from the current catalog projection. */
final readonly class Items
{
    public const CATALOG_MAX = 1000; // products in a whole-catalogue post

    public function __construct(private ProductRepository $products, private ShopRepository $shops)
    {
    }

    public function item(string $shopId, ?ShopProfile $shop, string $variantId, string $label, ?int $quantity): CampaignItem
    {
        $product = $this->products->byVariant($shopId, $variantId);
        $variant = $product?->variants[$variantId] ?? null;

        return new CampaignItem(
            $variantId,
            $product?->productId,
            $product !== null ? $product->title($variantId) : $label,
            $quantity,
            $variant?->sku,
            $product?->description,
            $product?->brand,
            $variant?->price($shop?->currency),
            $product !== null && $product->images !== [] ? $product->images[0] : null,
            $product !== null ? array_slice($product->images, 0, 4) : [],
            $product->version ?? 0,
        );
    }

    /** @return list<CampaignItem> a product's own post: one catalog item per active variant, no quantity */
    public function productItems(string $shopId, ?ShopProfile $shop, ProductRef $product): array
    {
        return array_map(fn (string $variantId): CampaignItem => $this->item($shopId, $shop, $variantId, $product->name, null), array_keys($product->variants));
    }

    /** @return list<CampaignItem> every active product's variants, no quantity (stock stays Meta's and TikTok's business) */
    public function catalogItems(string $shopId, ?ShopProfile $shop): array
    {
        $items = [];
        foreach ($this->products->active($shopId, self::CATALOG_MAX) as $product) {
            array_push($items, ...$this->productItems($shopId, $shop, $product));
        }

        return $items;
    }

    /** The campaign shows the products as they are now. */
    public function refreshed(Campaign $campaign): Campaign
    {
        $shop = $this->shops->get($campaign->shopId);
        if ($campaign->catalog) { // follows the catalogue: products added, removed or changed since
            $campaign->items = $this->catalogItems($campaign->shopId, $shop);

            return $campaign;
        }
        if ($campaign->productId !== null) { // follows the product: variants added or deactivated since
            $product = $this->products->get($campaign->shopId, $campaign->productId);
            if ($product !== null) {
                $campaign->items = $this->productItems($campaign->shopId, $shop, $product);
            }

            return $campaign;
        }
        $current = [];
        foreach ($campaign->items as $item) {
            if ($this->products->byVariant($campaign->shopId, $item->variantId) !== null) { // an unknown product keeps its reception label
                $current[$item->variantId] = $this->item($campaign->shopId, $shop, $item->variantId, $item->title, $item->quantity);
            }
        }
        $campaign->refresh($current);

        return $campaign;
    }
}
