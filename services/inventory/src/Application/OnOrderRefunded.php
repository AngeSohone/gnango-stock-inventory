<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Inventory\Domain\MovementReason;
use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Messaging\AsEventHandler;

/** An order was refunded: its quantities come back to the stock of the default location (reason `return`). */
#[AsEventHandler('sales.order.refunded.v1')]
final readonly class OnOrderRefunded
{
    public function __construct(private StockRepository $stock, private Warehouse $warehouse, private EventBus $events, private Clock $clock)
    {
    }

    /** @param array<string, mixed> $envelope */
    public function __invoke(array $envelope): void
    {
        $order = OrderLines::read($envelope);
        $location = $this->warehouse->defaultLocation($order['shop']);
        ksort($order['quantities']);
        foreach ($order['quantities'] as $variantId => $quantity) {
            $item = $this->warehouse->item($order['shop'], (string) $variantId, $location->id);
            $movement = $item->apply($quantity, MovementReason::RETURN, $this->clock->now(), null, false, $order['reference']);
            $this->stock->save($item);
            $this->stock->addMovement($movement);
            $this->events->publish($item->pullEvents());
        }
    }
}
