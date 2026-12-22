<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Kernel\Messaging\AsEventHandler;

/** An order was cancelled before payment: its held units go back on sale. */
#[AsEventHandler('sales.order.cancelled.v1')]
final readonly class OnOrderCancelled
{
    public function __construct(private ReservationDesk $desk)
    {
    }

    /** @param array<string, mixed> $envelope */
    public function __invoke(array $envelope): void
    {
        $order = OrderLines::read($envelope, needLines: false);
        $this->desk->cancel($order['shop'], $order['reference']);
    }
}
