<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\Payment;
use Gnango\Sales\Domain\PaymentMethod;
use Gnango\Sales\Domain\Sale;
use Gnango\Sales\Domain\ShopProfile;

/** An order with what goes with it: its shop, payments, sale, and (public pages) the methods the customer may pay with. */
final readonly class OrderView
{
    /**
     * @param list<Payment>       $payments
     * @param list<PaymentMethod> $methods
     */
    public function __construct(public Order $order, public ShopProfile $shop, public array $payments = [], public ?Sale $sale = null, public array $methods = [])
    {
    }
}
