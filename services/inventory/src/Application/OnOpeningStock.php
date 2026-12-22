<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Inventory\Domain\MovementReason;
use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Messaging\AsEventHandler;
use Gnango\Kernel\Money\Money;

/**
 * The owner entered starting quantities and costs while creating a product: they become `opening` movements in the default
 * location, once per variant (a variant that already has movements keeps its book).
 */
#[AsEventHandler('catalog.product.opening-stock.v1')]
final readonly class OnOpeningStock
{
    public function __construct(private StockRepository $stock, private Warehouse $warehouse, private EventBus $events, private Clock $clock)
    {
    }

    /** @param array<string, mixed> $envelope */
    public function __invoke(array $envelope): void
    {
        $data = $envelope['data'] ?? null;
        if (!is_array($data) || !is_string($data['shop_id'] ?? null) || !is_array($data['lines'] ?? null)) {
            throw new InvalidValue('a catalog.product.opening-stock event without shop_id and lines');
        }
        $shop = $data['shop_id'];
        $location = $this->warehouse->defaultLocation($shop);
        $now = $this->clock->now();
        foreach ($data['lines'] as $line) {
            if (!is_array($line) || !is_string($line['variant_id'] ?? null)) {
                throw new InvalidValue('an opening line needs a variant_id');
            }
            $cost = is_array($line['unit_cost'] ?? null) && is_int($line['unit_cost']['amount'] ?? null) && is_string($line['unit_cost']['currency'] ?? null)
                ? Money::of($line['unit_cost']['amount'], $line['unit_cost']['currency']) : null;
            $quantity = is_int($line['quantity'] ?? null) ? $line['quantity'] : 0;
            if ($this->stock->hasMovements($shop, $line['variant_id']) && $quantity > 0) {
                continue;
            }
            $item = $this->warehouse->item($shop, $line['variant_id'], $location->id);
            if ($quantity > 0) {
                $movement = $item->apply($quantity, MovementReason::OPENING, $now, $cost, false, 'opening');
                $this->stock->addMovement($movement);
            } elseif ($cost !== null) {
                $item->declareCost($cost);
            } else {
                continue;
            }
            $this->stock->save($item);
            $this->events->publish($item->pullEvents());
        }
    }
}
