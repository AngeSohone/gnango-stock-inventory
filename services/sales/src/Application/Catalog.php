<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Sales\Domain\CategoryRef;
use Gnango\Sales\Domain\PaymentMethod;
use Gnango\Sales\Domain\ShopProfile;

/** The shop's products on sale, each with its lowest price: the page shared on social networks. */
final readonly class Catalog
{
    /**
     * @param list<CatalogItem>                       $items
     * @param list<PaymentMethod>                     $methods
     * @param list<CategoryRef>                       $categories the ones that hold an item, with their parents
     * @param ?array{count: int, average: float|null} $reviews    what customers say about the shop
     */
    public function __construct(public ShopProfile $shop, public array $items, public array $methods, public array $categories, public ?array $reviews)
    {
    }
}
