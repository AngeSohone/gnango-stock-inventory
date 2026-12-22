<?php

declare(strict_types=1);

namespace Gnango\Catalog\Application;

use Gnango\Catalog\Domain\CatalogError;
use Gnango\Catalog\Domain\Product;
use Gnango\Catalog\Domain\VariantSpec;
use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\AlreadyExists;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Error\VersionConflict;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;

/** Products and their variants: create, read, search, change under `If-Match`, archive, scan, put a sale on many at once. */
final readonly class Products
{
    public const MAX_PAGE = 200;

    public function __construct(
        private ProductRepository $products,
        private CategoryRepository $categories,
        private ProviderRepository $providers,
        private ShopSettingsRepository $settings,
        private EventBus $events,
        private Clock $clock,
        private UnitOfWork $unitOfWork,
    ) {
    }

    /**
     * @param list<VariantSpec>    $variants
     * @param array<string, mixed> $details  category_id, brand, description, unit, tax_rate, images, provider_id, video, discount
     */
    public function create(Actor $actor, string $name, array $variants, array $details = [], bool $published = true): Product
    {
        $actor->require(Permission::CATALOG_WRITE);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($shop, $name, $variants, $details, $published): Product {
            $this->checkReferences($shop, $details);
            $product = Product::create($shop, $name, $variants, $this->clock->now(), $this->baseCurrency($shop), $details, $published);
            $this->ensureUnique($shop, $product);
            $this->products->add($product);
            $this->events->publish($product->pullEvents());

            return $product;
        });
    }

    public function get(Actor $actor, string $id): Product
    {
        $actor->require(Permission::CATALOG_READ);

        return $this->unitOfWork->transactional($actor->shop(), fn (): Product => $this->products->get($actor->shop(), $id) ?? throw new NotFound('product not found'));
    }

    /** @return list<Product> */
    public function list(Actor $actor, ?string $query = null, ?string $categoryId = null, ?string $providerId = null, ?bool $active = true, ?string $after = null, int $limit = 50): array
    {
        $actor->require(Permission::CATALOG_READ);

        return $this->unitOfWork->transactional($actor->shop(), fn (): array => $this->products->search($actor->shop(), $query, $categoryId, $active, $after, max(1, min($limit, self::MAX_PAGE)), $providerId));
    }

    /** POS scanning: find a product by reference, barcode or QR code. */
    public function lookup(Actor $actor, string $code): Product
    {
        $actor->require(Permission::CATALOG_READ);
        $code = trim($code);

        return $this->unitOfWork->transactional($actor->shop(), fn (): Product => $this->products->byCode($actor->shop(), $code) ?? throw new NotFound("no product with reference, barcode or QR code '{$code}'"));
    }

    /** @param array<string, mixed> $changes */
    public function update(Actor $actor, string $id, int $expectedVersion, array $changes): Product
    {
        return $this->change($actor, $id, $expectedVersion, function (Product $product, ?Currency $currency) use ($actor, $changes): void {
            $this->checkReferences($actor->shop(), $changes);
            $product->update($changes, $currency);
        });
    }

    public function addVariant(Actor $actor, string $id, int $expectedVersion, VariantSpec $spec): Product
    {
        return $this->change($actor, $id, $expectedVersion, static function (Product $product, ?Currency $currency) use ($spec): void {
            $product->addVariant($spec, $currency);
        });
    }

    public function updateVariant(Actor $actor, string $id, string $variantId, int $expectedVersion, VariantSpec $spec): Product
    {
        return $this->change($actor, $id, $expectedVersion, static function (Product $product, ?Currency $currency) use ($variantId, $spec): void {
            $product->updateVariant($variantId, $spec, $currency);
        });
    }

    public function archive(Actor $actor, string $id, int $expectedVersion): Product
    {
        return $this->change($actor, $id, $expectedVersion, static function (Product $product): void {
            $product->archive();
        });
    }

    /**
     * A sale on many products at once: the chosen ones, a category, or the whole shop. A null discount ends it. Each product
     * follows the usual path (version, `catalog.product.updated.v1`), so sales sees it.
     *
     * @param ?list<string>         $productIds
     * @param ?array<string, mixed> $discount
     */
    public function setDiscounts(Actor $actor, ?array $productIds, ?string $categoryId, bool $all, ?array $discount): int
    {
        $actor->require(Permission::CATALOG_WRITE);
        if (($productIds === null || $productIds === []) && $categoryId === null && !$all) {
            throw new CatalogError('choose products, a category, or the whole shop', 'NOTHING_SELECTED');
        }
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($shop, $productIds, $categoryId, $discount): int {
            $found = [];
            if ($productIds !== null && $productIds !== []) {
                foreach ($productIds as $id) {
                    $product = $this->products->get($shop, $id, lock: true);
                    if ($product !== null) {
                        $found[] = $product;
                    }
                }
            } else {
                $after = null;
                do {
                    $page = $this->products->search($shop, null, $categoryId, true, $after, self::MAX_PAGE);
                    $found = [...$found, ...$page];
                    $after = $page === [] ? null : $page[array_key_last($page)]->id;
                } while (count($page) === self::MAX_PAGE);
            }
            $changed = 0;
            foreach ($found as $product) {
                if (!$product->active()) {
                    continue;
                }
                $product->update(['discount' => $discount]);
                $this->products->update($product);
                $this->events->publish($product->pullEvents());
                ++$changed;
            }

            return $changed;
        });
    }

    /**
     * Operations: announce every category and product of a shop again, so a rebuilt consumer (inventory, sales) catches up. Safe to repeat.
     */
    public function republish(Actor $actor): int
    {
        $actor->require(Permission::CATALOG_WRITE);
        $shop = $actor->shop();
        $this->unitOfWork->transactional($shop, function () use ($shop): void {
            foreach ($this->categories->all($shop) as $category) {
                $category->republish();
                $this->categories->update($category);
                $this->events->publish($category->pullEvents());
            }
        });
        $count = 0;
        $after = null;
        do {
            $page = $this->unitOfWork->transactional($shop, function () use ($shop, $after): array {
                $page = $this->products->search($shop, null, null, null, $after, self::MAX_PAGE);
                foreach ($page as $product) {
                    $product->republish();
                    $this->products->update($product);
                    $this->events->publish($product->pullEvents());
                }

                return $page;
            });
            $count += count($page);
            $after = $page === [] ? null : $page[array_key_last($page)]->id;
        } while (count($page) === self::MAX_PAGE);

        return $count;
    }

    /** @param callable(Product, ?Currency): void $apply */
    private function change(Actor $actor, string $id, int $expectedVersion, callable $apply): Product
    {
        $actor->require(Permission::CATALOG_WRITE);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($shop, $id, $expectedVersion, $apply): Product {
            $product = $this->products->get($shop, $id, lock: true) ?? throw new NotFound('product not found');
            if ($product->version() !== $expectedVersion) {
                throw new VersionConflict("the resource was modified (current version {$product->version()})");
            }
            $apply($product, $this->baseCurrency($shop));
            $this->ensureUnique($shop, $product);
            $this->products->update($product);
            $this->events->publish($product->pullEvents());

            return $product;
        });
    }

    private function baseCurrency(string $shop): ?Currency
    {
        $settings = $this->settings->get($shop);

        return $settings === null ? null : Currency::tryFrom($settings['currency']);
    }

    /** @param array<string, mixed> $details */
    private function checkReferences(string $shop, array $details): void
    {
        $category = $details['category_id'] ?? null;
        if (is_string($category) && $this->categories->get($shop, $category) === null) {
            throw new NotFound('category not found');
        }
        $providerId = $details['provider_id'] ?? null;
        if (is_string($providerId)) {
            $provider = $this->providers->get($shop, $providerId) ?? throw new NotFound('provider not found');
            if (!$provider->active()) {
                throw new CatalogError("provider '{$provider->name()}' is inactive", 'PROVIDER_INACTIVE', 'provider_id');
            }
        }
    }

    private function ensureUnique(string $shop, Product $product): void
    {
        $taken = $this->products->takenSkus($shop, $product->skus(), $product->id);
        if ($taken !== []) {
            sort($taken);
            throw new AlreadyExists('references already used by another product: '.implode(', ', $taken), 'DUPLICATE_SKU');
        }
        $codes = $product->qrCodes();
        $takenQr = $codes === [] ? [] : $this->products->takenQrCodes($shop, $codes, $product->id);
        if ($takenQr !== []) {
            sort($takenQr);
            throw new AlreadyExists('QR codes already used by another product: '.implode(', ', $takenQr), 'DUPLICATE_QR_CODE');
        }
    }
}
