<?php

declare(strict_types=1);

namespace Gnango\Catalog\Domain;

use Gnango\Kernel\Event\DomainEvent;
use Gnango\Kernel\Event\Versioned;

/** Something about a product: the whole product as it is, so a consumer keeps only the newest version. */
abstract readonly class ProductEvent implements DomainEvent, Versioned
{
    /**
     * @param list<string>               $images
     * @param list<array<string, mixed>> $variants
     * @param ?array<string, mixed>      $discount
     */
    public function __construct(
        public string $productId,
        public string $shopId,
        public int $version,
        public string $name,
        public ?string $categoryId,
        public ?string $brand,
        public string $unit,
        public array $images,
        public ?string $video,
        public bool $active,
        public bool $published,
        public array $variants,
        public ?string $providerId,
        public ?string $taxRate,
        public ?array $discount,
    ) {
    }

    public function subject(): string
    {
        return $this->productId;
    }

    public function shopId(): string
    {
        return $this->shopId;
    }

    public function aggregateVersion(): int
    {
        return $this->version;
    }

    public function data(): array
    {
        return [
            'product_id' => $this->productId,
            'shop_id' => $this->shopId,
            'name' => $this->name,
            'category_id' => $this->categoryId,
            'brand' => $this->brand,
            'unit' => $this->unit,
            'images' => $this->images,
            'video' => $this->video,
            'active' => $this->active,
            'published' => $this->published,
            'variants' => $this->variants,
            'skus' => array_map(static fn (array $v): string => (string) $v['sku'], $this->variants),
            'provider_id' => $this->providerId,
            'tax_rate' => $this->taxRate,
            'discount' => $this->discount,
        ];
    }
}
