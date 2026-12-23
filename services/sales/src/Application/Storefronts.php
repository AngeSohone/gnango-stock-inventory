<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Money\Money;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Sales\Application\Payments\PaymentMethods;
use Gnango\Sales\Domain\CategoryRef;
use Gnango\Sales\Domain\ProductRef;
use Gnango\Sales\Domain\ShopProfile;

/** The public pages' reads: a product's payment page, the shop's catalogue, a subdomain's shop. */
final readonly class Storefronts
{
    public const CATALOG_MAX = 100;

    public function __construct(
        private ShopRepository $shops,
        private ProductRepository $products,
        private CategoryRepository $categories,
        private AvailabilityRepository $availability,
        private ReviewRepository $reviews,
        private PaymentMethods $methods,
        private Clock $clock,
        private UnitOfWork $unitOfWork,
    ) {
    }

    public function product(string $shopId, string $productId): Storefront
    {
        [$shop, $product, $available] = $this->unitOfWork->transactional($shopId, function () use ($shopId, $productId): array {
            $shop = $this->ready($shopId);
            $product = $this->products->get($shopId, $productId);
            if ($product === null || !$product->active || $product->variants === []) {
                throw new NotFound('product not found');
            }

            return [$shop, $product, $this->availability->available($shopId, array_keys($product->variants))];
        });
        $now = $this->clock->now();
        $sale = $product->sale($now);
        $variants = [];
        foreach ($product->variants as $variantId => $info) {
            $variants[] = new StorefrontVariant((string) $variantId, $info->label() ?: $product->name, $product->priceAt((string) $variantId, $shop->currency, $now), ($available[$variantId] ?? 0) > 0, $sale !== null ? $info->price($shop->currency) : null);
        }

        return new Storefront($shop, $product, $variants, $this->methods->for($shop, $now), $sale);
    }

    /** A subdomain to its shop (404 when no shop has it, or it is not a shop with a catalogue yet). */
    public function bySlug(string $slug): ShopProfile
    {
        $shop = $this->unitOfWork->system(fn (): ?ShopProfile => $this->shops->bySlug(strtolower(trim($slug))));
        if ($shop === null || !$shop->ready()) {
            throw new NotFound('shop not found');
        }

        return $shop;
    }

    public function catalog(string $shopId): Catalog
    {
        [$shop, $products, $known, $available, $summaries] = $this->unitOfWork->transactional($shopId, function () use ($shopId): array {
            $shop = $this->ready($shopId);
            $products = $this->products->onSale($shopId, self::CATALOG_MAX);
            $known = [];
            foreach ($this->categories->forShop($shopId) as $c) {
                $known[$c->categoryId] = $c;
            }
            $variantIds = [];
            foreach ($products as $p) {
                array_push($variantIds, ...array_map('strval', array_keys($p->variants)));
            }

            return [$shop, $products, $known, $this->availability->available($shopId, $variantIds), $this->reviews->summaries($shopId, [$shopId, ...array_map(static fn (ProductRef $p): string => $p->productId, $products)])];
        });
        $now = $this->clock->now();
        $items = [];
        foreach ($products as $p) {
            $sale = $p->sale($now);
            $variants = [];
            $prices = [];
            $any = false;
            foreach ($p->variants as $variantId => $info) {
                $variantId = (string) $variantId;
                $price = $p->priceAt($variantId, $shop->currency, $now);
                $in = ($available[$variantId] ?? 0) > 0;
                $any = $any || $in;
                if ($price !== null) {
                    $prices[] = $price;
                }
                $variants[] = new StorefrontVariant($variantId, $info->label() ?: $p->name, $price, $in, $sale !== null ? $info->price($shop->currency) : null);
            }
            usort($prices, static fn (Money $a, Money $b): int => $a->amount <=> $b->amount);
            $items[] = new CatalogItem($p, $prices[0] ?? null, $any, $p->categoryId !== null ? ($known[$p->categoryId] ?? null) : null, $variants, $summaries[$p->productId] ?? null, $sale);
        }
        $used = [];
        foreach ($items as $item) {
            $c = $item->category;
            while ($c !== null && !isset($used[$c->categoryId])) { // the parent too, so the tree is whole
                $used[$c->categoryId] = $c;
                $c = $c->parentId !== null ? ($known[$c->parentId] ?? null) : null;
            }
        }
        $categories = array_values($used);
        usort($categories, static fn (CategoryRef $a, CategoryRef $b): int => [$a->parentId !== null, mb_strtolower($a->name)] <=> [$b->parentId !== null, mb_strtolower($b->name)]);

        return new Catalog($shop, $items, $this->methods->for($shop, $now), $categories, $summaries[$shopId] ?? null);
    }

    private function ready(string $shopId): ShopProfile
    {
        $shop = $this->shops->get($shopId);
        if ($shop === null || !$shop->ready()) {
            throw new NotFound('shop not found');
        }

        return $shop;
    }
}
