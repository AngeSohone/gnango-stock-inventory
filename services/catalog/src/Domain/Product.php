<?php

declare(strict_types=1);

namespace Gnango\Catalog\Domain;

use Gnango\Kernel\Error\AlreadyExists;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Event\AggregateRoot;
use Gnango\Kernel\Id\Ids;
use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;

/** What the shop sells, with its variants (sizes, colours). Every change bumps `version` and announces the whole product. */
final class Product extends AggregateRoot
{
    public const MAX_IMAGES = 4; // the main photo + 3 (social catalogues, payment page)
    public const MAX_VARIANTS = 200;

    /**
     * @param list<Variant>         $variants
     * @param list<string>          $images
     * @param ?array<string, mixed> $discount
     */
    private function __construct(
        public readonly string $id,
        public readonly string $shopId,
        private string $name,
        private array $variants,
        private ?string $categoryId,
        private ?string $brand,
        private ?string $description,
        private Unit $unit,
        private ?string $taxRate,
        private ?array $discount,
        private array $images,
        private ?string $video,
        private bool $active,
        private bool $published,
        private ?string $providerId,
        private int $version,
        public readonly \DateTimeImmutable $createdAt,
    ) {
    }

    /**
     * @param list<VariantSpec>    $variants
     * @param array<string, mixed> $details  category_id, brand, description, unit, tax_rate, images, provider_id, video, discount
     */
    public static function create(string $shopId, string $name, array $variants, \DateTimeImmutable $now, ?Currency $baseCurrency = null, array $details = [], bool $published = true): self
    {
        $clean = (string) Text::clean($name, 'name', 160, true);
        if ($variants === []) {
            throw new CatalogError('a product needs at least one variant', 'VARIANT_REQUIRED', 'variants');
        }
        if (count($variants) > self::MAX_VARIANTS) {
            throw new CatalogError('at most '.self::MAX_VARIANTS.' variants', 'TOO_MANY_VARIANTS', 'variants');
        }
        $product = new self(Ids::new(), $shopId, $clean, array_map(static fn (VariantSpec $v): Variant => Variant::build($v, $clean), $variants), null, null, null, Unit::PIECE, null, null, [], null, true, $published, null, 1, $now);
        $product->setDetails($details);
        $product->checkVariants($baseCurrency);
        $product->record(new ProductCreated(...$product->eventArguments(1)));

        return $product;
    }

    /**
     * Rebuilds a stored product: no validation (it was valid when saved) and no event.
     *
     * @param list<Variant>         $variants
     * @param list<string>          $images
     * @param ?array<string, mixed> $discount
     */
    public static function restore(string $id, string $shopId, string $name, array $variants, ?string $categoryId, ?string $brand, ?string $description, Unit $unit, ?string $taxRate, ?array $discount, array $images, ?string $video, bool $active, bool $published, ?string $providerId, int $version, \DateTimeImmutable $createdAt): self
    {
        return new self($id, $shopId, $name, $variants, $categoryId, $brand, $description, $unit, $taxRate, $discount, $images, $video, $active, $published, $providerId, $version, $createdAt);
    }

    // -- commands ---------------------------------------------------------------------------------------

    /** @param array<string, mixed> $changes only the keys present change; null clears what can be cleared */
    public function update(array $changes, ?Currency $baseCurrency = null): void
    {
        if (array_key_exists('name', $changes)) {
            $this->name = (string) Text::clean(is_string($changes['name']) ? $changes['name'] : null, 'name', 160, true);
            unset($changes['name']);
        }
        $this->setDetails($changes);
        $this->checkVariants($baseCurrency);
        $this->announce();
    }

    public function addVariant(VariantSpec $spec, ?Currency $baseCurrency = null): Variant
    {
        if (count($this->variants) >= self::MAX_VARIANTS) {
            throw new CatalogError('at most '.self::MAX_VARIANTS.' variants', 'TOO_MANY_VARIANTS', 'variants');
        }
        $variant = Variant::build($spec, $this->name);
        $this->variants[] = $variant;
        $this->checkVariants($baseCurrency);
        $this->announce();

        return $variant;
    }

    public function updateVariant(string $variantId, VariantSpec $spec, ?Currency $baseCurrency = null): Variant
    {
        $current = $this->variant($variantId);
        $replacement = Variant::build($spec, $this->name, $variantId);
        $replacement->costPrice = $current->costPrice;
        if ($spec->sku === null || trim($spec->sku) === '') {
            $replacement->sku = $current->sku;
        }
        $this->variants = array_map(static fn (Variant $v): Variant => $v->id === $variantId ? $replacement : $v, $this->variants);
        $this->checkVariants($baseCurrency);
        $this->announce();

        return $replacement;
    }

    /**
     * A batch of edits (an import changes details and several variants) must reach consumers as ONE change: one version, one
     * announcement carrying the final state.
     */
    public function consolidate(int $fromVersion): void
    {
        $this->pullEvents();
        $this->version = $fromVersion;
        $this->announce();
    }

    /**
     * Stock on hand and purchase cost declared by an import. Inventory applies it to variants that never had a stock movement,
     * so importing a file again never adds the stock twice.
     *
     * @param list<array{variant_id: string, quantity: ?int, unit_cost: ?array{amount: int, currency: string}}> $lines
     */
    public function declareOpeningStock(array $lines): void
    {
        $this->record(new OpeningStockDeclared($this->id, $this->shopId, $lines));
    }

    public function archive(): void
    {
        $this->active = false;
        ++$this->version;
        $this->record(new ProductArchived($this->id, $this->shopId, $this->version, array_map(static fn (Variant $v): string => $v->id, $this->variants)));
    }

    /** Projection of the weighted-average cost computed by inventory. Returns true when it changed. */
    public function recordCost(string $variantId, Money $cost): bool
    {
        $variant = $this->variant($variantId);
        if ($variant->costPrice !== null && $variant->costPrice->amount === $cost->amount && $variant->costPrice->currency === $cost->currency) {
            return false;
        }
        $variant->costPrice = $cost;

        return true;
    }

    /** Announces the product as it is (`catalog.product.updated.v1`): consumers rebuild their projections. */
    public function republish(): void
    {
        $this->announce();
    }

    // -- queries ----------------------------------------------------------------------------------------

    public function variant(string $variantId): Variant
    {
        foreach ($this->variants as $variant) {
            if ($variant->id === $variantId) {
                return $variant;
            }
        }

        throw new NotFound('variant not found');
    }

    /** @return list<string> */
    public function skus(): array
    {
        return array_map(static fn (Variant $v): string => $v->sku->value, $this->variants);
    }

    /** @return list<string> */
    public function qrCodes(): array
    {
        $codes = [];
        foreach ($this->variants as $variant) {
            if ($variant->qrCode !== null) {
                $codes[] = $variant->qrCode->value;
            }
        }

        return $codes;
    }

    /** @return list<Variant> */
    public function variants(): array
    {
        return $this->variants;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function categoryId(): ?string
    {
        return $this->categoryId;
    }

    public function brand(): ?string
    {
        return $this->brand;
    }

    public function description(): ?string
    {
        return $this->description;
    }

    public function unit(): Unit
    {
        return $this->unit;
    }

    public function taxRate(): ?string
    {
        return $this->taxRate;
    }

    /** @return ?array<string, mixed> */
    public function discount(): ?array
    {
        return $this->discount;
    }

    /** @return list<string> */
    public function images(): array
    {
        return $this->images;
    }

    public function video(): ?string
    {
        return $this->video;
    }

    public function active(): bool
    {
        return $this->active;
    }

    public function published(): bool
    {
        return $this->published;
    }

    public function providerId(): ?string
    {
        return $this->providerId;
    }

    public function version(): int
    {
        return $this->version;
    }

    /** @return array<string, mixed> */
    public function toArray(bool $showCost): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'category_id' => $this->categoryId,
            'brand' => $this->brand,
            'description' => $this->description,
            'unit' => $this->unit->value,
            'tax_rate' => $this->taxRate,
            'discount' => $this->discount,
            'images' => $this->images,
            'video' => $this->video,
            'active' => $this->active,
            'published' => $this->published,
            'provider_id' => $this->providerId,
            'version' => $this->version,
            'variants' => array_map(static fn (Variant $v): array => $v->toArray($showCost), $this->variants),
        ];
    }

    // -- internals --------------------------------------------------------------------------------------

    /** @param array<string, mixed> $changes */
    private function setDetails(array $changes): void
    {
        foreach ($changes as $key => $value) {
            switch ($key) {
                case 'category_id':
                    $this->categoryId = $value === null ? null : (is_string($value) ? $value : throw new CatalogError('category_id must be text', 'INVALID_VALUE', 'category_id'));
                    break;
                case 'provider_id':
                    $this->providerId = $value === null ? null : (is_string($value) ? $value : throw new CatalogError('provider_id must be text', 'INVALID_VALUE', 'provider_id'));
                    break;
                case 'brand':
                    $this->brand = Text::clean(is_string($value) || $value === null ? $value : throw new CatalogError('brand must be text', 'INVALID_VALUE', 'brand'), 'brand', 80);
                    break;
                case 'description':
                    $this->description = Text::clean(is_string($value) || $value === null ? $value : throw new CatalogError('description must be text', 'INVALID_VALUE', 'description'), 'description', 5000);
                    break;
                case 'unit':
                    $this->unit = $value instanceof Unit ? $value : Unit::parse((string) $value);
                    break;
                case 'discount':
                    $this->discount = $value === null ? null : Discount::check(is_array($value) ? $value : throw new CatalogError('give the discount in percent', 'INVALID_DISCOUNT', 'discount'));
                    break;
                case 'tax_rate':
                    $this->taxRate = $this->rate($value);
                    break;
                case 'images':
                    if (!is_array($value) || !array_is_list($value) || count($value) > self::MAX_IMAGES) {
                        throw new CatalogError('at most '.self::MAX_IMAGES.' images', 'TOO_MANY_IMAGES', 'images');
                    }
                    $this->images = array_map(static fn (mixed $i): string => is_string($i) ? $i : throw new CatalogError('an image is a URL', 'INVALID_IMAGE', 'images'), $value);
                    break;
                case 'video':
                    if ($value !== null && !(is_string($value) && $value !== '' && strlen($value) <= 512 && preg_match('#^https?://#', $value) === 1)) {
                        throw new CatalogError('video must be the URL of an uploaded video', 'INVALID_VIDEO', 'video');
                    }
                    $this->video = $value;
                    break;
                case 'active':
                    $this->active = (bool) $value;
                    break;
                case 'published':
                    $this->published = (bool) $value;
                    break;
                default:
                    throw new CatalogError("unknown product field {$key}", 'UNKNOWN_FIELD', (string) $key);
            }
        }
    }

    private function rate(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
            throw new CatalogError('tax rate must be a number', 'INVALID_TAX_RATE', 'tax_rate');
        }
        $rate = (float) $value;
        if ($rate < 0 || $rate > 100) {
            throw new CatalogError('tax rate must be between 0 and 100', 'INVALID_TAX_RATE', 'tax_rate');
        }

        return number_format($rate, 2, '.', '');
    }

    private function checkVariants(?Currency $baseCurrency): void
    {
        $skus = $this->skus();
        if (count($skus) !== count(array_unique($skus))) {
            throw new AlreadyExists('two variants have the same reference', 'DUPLICATE_SKU');
        }
        $qr = $this->qrCodes();
        if (count($qr) !== count(array_unique($qr))) {
            throw new AlreadyExists('two variants have the same QR code', 'DUPLICATE_QR_CODE');
        }
        if ($baseCurrency !== null) {
            $missing = [];
            foreach ($this->variants as $variant) {
                if (!isset($variant->prices[$baseCurrency->value])) {
                    $missing[] = $variant->sku->value;
                }
            }
            if ($missing !== []) {
                throw new CatalogError('variants '.implode(', ', $missing)." need a price in the shop currency {$baseCurrency->value}", 'BASE_CURRENCY_PRICE_REQUIRED', 'prices');
            }
        }
    }

    private function announce(): void
    {
        $this->record(new ProductUpdated(...$this->eventArguments(++$this->version)));
    }

    /** @return array<string, mixed> */
    private function eventArguments(int $version): array
    {
        return [
            'productId' => $this->id,
            'shopId' => $this->shopId,
            'version' => $version,
            'name' => $this->name,
            'categoryId' => $this->categoryId,
            'brand' => $this->brand,
            'unit' => $this->unit->value,
            'images' => $this->images,
            'video' => $this->video,
            'active' => $this->active,
            'published' => $this->published,
            'variants' => array_map(static fn (Variant $v): array => $v->snapshot(), $this->variants),
            'providerId' => $this->providerId,
            'taxRate' => $this->taxRate,
            'discount' => $this->discount,
        ];
    }
}
