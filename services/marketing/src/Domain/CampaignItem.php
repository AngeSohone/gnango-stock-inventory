<?php

declare(strict_types=1);

namespace Gnango\Marketing\Domain;

use Gnango\Kernel\Money\Money;

/** One variant of a campaign: what a social shop shows for it. */
final class CampaignItem
{
    /** @param list<string> $images all photos, main first (at most 4) */
    public function __construct(
        public readonly string $variantId,
        public readonly ?string $productId,
        public readonly string $title,
        public ?int $quantity, // received quantity (supply campaign); null for a product's own post
        public readonly ?string $sku = null,
        public readonly ?string $description = null,
        public readonly ?string $brand = null,
        public readonly ?Money $price = null,
        public readonly ?string $image = null,
        public readonly array $images = [],
        public readonly int $productVersion = 0, // catalog version the details come from
    ) {
    }

    /** @return list<string> why a social shop would refuse this product (it is then skipped, not the whole post) */
    public function problems(): array
    {
        $out = [];
        if ($this->productId === null) {
            $out[] = 'unknown_product';
        }
        if ($this->price === null) {
            $out[] = 'no_price';
        }
        if ($this->image === null || $this->image === '') {
            $out[] = 'no_image';
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'variant_id' => $this->variantId,
            'product_id' => $this->productId,
            'title' => $this->title,
            'quantity' => $this->quantity,
            'sku' => $this->sku,
            'description' => $this->description,
            'brand' => $this->brand,
            'price' => $this->price?->toArray(),
            'image' => $this->image,
            'images' => $this->images,
            'product_version' => $this->productVersion,
        ];
    }

    /** @param array<string, mixed> $d */
    public static function fromArray(array $d): self
    {
        $price = is_array($d['price'] ?? null) ? Money::of((int) $d['price']['amount'], (string) $d['price']['currency']) : null;

        return new self((string) $d['variant_id'], isset($d['product_id']) ? (string) $d['product_id'] : null, (string) $d['title'], isset($d['quantity']) ? (int) $d['quantity'] : null, isset($d['sku']) ? (string) $d['sku'] : null, isset($d['description']) ? (string) $d['description'] : null, isset($d['brand']) ? (string) $d['brand'] : null, $price, isset($d['image']) ? (string) $d['image'] : null, array_values(array_map('strval', (array) ($d['images'] ?? []))), (int) ($d['product_version'] ?? 0));
    }

    public function withQuantity(?int $quantity): self
    {
        return new self($this->variantId, $this->productId, $this->title, $quantity, $this->sku, $this->description, $this->brand, $this->price, $this->image, $this->images, $this->productVersion);
    }
}
