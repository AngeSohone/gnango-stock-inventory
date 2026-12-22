<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Kernel\Messaging\AsEventHandler;

/**
 * An order was paid: its held units become a sale; without a hold (an order paid at once) the sale is recorded directly. One
 * delivery is one transaction, so a redelivery changes nothing and a failure leaves no half-sale.
 */
#[AsEventHandler('sales.order.paid.v1')]
final readonly class OnOrderPaid
{
    public function __construct(private ReservationDesk $desk)
    {
    }

    /** @param array<string, mixed> $envelope */
    public function __invoke(array $envelope): void
    {
        $order = OrderLines::read($envelope);
        $this->desk->settle($order['shop'], $order['reference'], $order['quantities']);
    }
}
