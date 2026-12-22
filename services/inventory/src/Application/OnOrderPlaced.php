<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Kernel\Messaging\AsEventHandler;

/** An order was placed and awaits payment: its units are held (all or nothing) until it is paid, cancelled or the hold expires. */
#[AsEventHandler('sales.order.placed.v1')]
final readonly class OnOrderPlaced
{
    public function __construct(private ReservationDesk $desk)
    {
    }

    /** @param array<string, mixed> $envelope */
    public function __invoke(array $envelope): void
    {
        $order = OrderLines::read($envelope);
        $data = $envelope['data'];
        $minutes = is_array($data) && is_int($data['hold_minutes'] ?? null) ? max(1, min($data['hold_minutes'], 10080)) : 30;
        $this->desk->hold($order['shop'], $order['reference'], $order['quantities'], null, new \DateInterval("PT{$minutes}M"));
    }
}
