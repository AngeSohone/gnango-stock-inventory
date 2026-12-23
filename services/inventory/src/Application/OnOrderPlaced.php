<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Messaging\AsEventHandler;

/** An order was placed and awaits payment: its units are held (all or nothing) until it is paid, cancelled or the hold expires. */
#[AsEventHandler('sales.order.placed.v1')]
final readonly class OnOrderPlaced
{
    public function __construct(private ReservationDesk $desk, private Clock $clock)
    {
    }

    /** @param array<string, mixed> $envelope */
    public function __invoke(array $envelope): void
    {
        $order = OrderLines::read($envelope);
        $data = $envelope['data'];
        $minutes = 30;
        if (is_array($data) && is_string($data['expires_at'] ?? null) && $data['expires_at'] !== '') {
            // sales says until when the customer may pay: hold the units for exactly that long (1 minute to 7 days)
            $seconds = (new \DateTimeImmutable($data['expires_at']))->getTimestamp() - $this->clock->now()->getTimestamp();
            $minutes = max(1, min(intdiv($seconds + 59, 60), 10080));
        } elseif (is_array($data) && is_int($data['hold_minutes'] ?? null)) {
            $minutes = max(1, min($data['hold_minutes'], 10080));
        }
        $this->desk->hold($order['shop'], $order['reference'], $order['quantities'], null, new \DateInterval("PT{$minutes}M"));
    }
}
