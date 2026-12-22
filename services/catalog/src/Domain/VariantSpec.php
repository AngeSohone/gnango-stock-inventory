<?php

declare(strict_types=1);

namespace Gnango\Catalog\Domain;

use Gnango\Kernel\Money\Money;

/** What a caller says about a variant (a new one, or the replacement of an existing one). */
final readonly class VariantSpec
{
    /**
     * @param list<Money>           $prices
     * @param array<string, string> $attributes
     */
    public function __construct(
        public array $prices,
        public ?string $sku = null,
        public ?string $barcode = null,
        public array $attributes = [],
        public int $minStock = 0,
        public bool $active = true,
        public ?string $qrCode = null,
        public ?string $title = null,
    ) {
    }
}
