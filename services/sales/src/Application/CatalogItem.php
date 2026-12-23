<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Money\Money;
use Gnango\Sales\Domain\CategoryRef;
use Gnango\Sales\Domain\ProductRef;
use Gnango\Sales\Domain\Promo;

final readonly class CatalogItem
{
    /**
     * @param list<StorefrontVariant>                 $variants
     * @param ?array{count: int, average: float|null} $reviews
     */
    public function __construct(public ProductRef $product, public ?Money $priceFrom, public bool $available, public ?CategoryRef $category, public array $variants, public ?array $reviews, public ?Promo $sale)
    {
    }
}
