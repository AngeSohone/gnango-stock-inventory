<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Messaging\AsEventHandler;

/** The customer pays by transfer or on delivery: the held units wait longer (never shorter). */
#[AsEventHandler('sales.order.hold-extended.v1')]
final readonly class OnOrderHoldExtended
{
    public function __construct(private ReservationDesk $desk)
    {
    }

    /** @param array<string, mixed> $envelope */
    public function __invoke(array $envelope): void
    {
        $order = OrderLines::read($envelope, needLines: false);
        $until = $envelope['data']['hold_until'] ?? $envelope['data']['expires_at'] ?? null;
        if (!is_string($until)) {
            throw new InvalidValue('sales.order.hold-extended.v1 without hold_until');
        }
        $this->desk->extend($order['shop'], $order['reference'], new \DateTimeImmutable($until));
    }
}
