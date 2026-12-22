<?php

declare(strict_types=1);

namespace Gnango\Inventory\Domain;

/** What catalog told us about a variant: its label, minimum stock, whether it is still sold, and its category. */
final readonly class VariantRef
{
    public function __construct(
        public string $variantId,
        public string $shopId,
        public string $productId,
        public string $label,
        public int $minStock = 0,
        public bool $active = true,
        public ?string $categoryId = null,
    ) {
    }
}
