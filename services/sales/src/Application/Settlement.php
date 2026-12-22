<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Clock\Clock;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\PaymentMethod;

/** What happens when money is received for an order: it is paid, with a receipt number, and counted in its customer's totals. */
final readonly class Settlement
{
    public function __construct(private Numbers $numbers, private Customers $customers, private Clock $clock)
    {
    }

    public function __invoke(Order $order, PaymentMethod $method): void
    {
        $now = $this->clock->now();
        $order->markPaid($method, $this->numbers->receipt($order->shopId, $now), $now);
        $this->customers->recordPurchase($order);
    }
}
