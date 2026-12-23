<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Sales\Domain\PaymentMethod;
use Gnango\Sales\Domain\ProductRef;
use Gnango\Sales\Domain\Promo;
use Gnango\Sales\Domain\ShopProfile;

/** What the payment page of one product shows. */
final readonly class Storefront
{
    /**
     * @param list<StorefrontVariant> $variants
     * @param list<PaymentMethod>     $methods
     */
    public function __construct(public ShopProfile $shop, public ProductRef $product, public array $variants, public array $methods, public ?Promo $sale = null, public int $maxQuantity = Checkout::MAX_ONLINE_UNITS)
    {
    }
}
