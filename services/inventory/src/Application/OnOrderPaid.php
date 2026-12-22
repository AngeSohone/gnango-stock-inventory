<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Inventory\Domain\MovementReason;
use Gnango\Inventory\Domain\StockItem;
use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Messaging\AsEventHandler;

/**
 * An order was paid: its quantities leave the stock of the default location. One delivery is one transaction
 * (inbox check, every line, events), so a redelivery changes nothing and a failure leaves no half-sale.
 */
#[AsEventHandler('sales.order.paid.v1')]
final readonly class OnOrderPaid
{
    public function __construct(
        private StockRepository $stock,
        private VariantRefRepository $variants,
        private DefaultLocation $defaultLocation,
        private EventBus $events,
        private Clock $clock,
    ) {
    }

    /** @param array<string, mixed> $envelope */
    public function __invoke(array $envelope): void
    {
        $shop = $envelope['shopid'] ?? null;
        $data = $envelope['data'] ?? null;
        if (!is_string($shop) || !is_array($data) || !is_string($data['order_id'] ?? null) || !is_array($data['lines'] ?? null)) {
            throw new InvalidValue('sales.order.paid.v1 without shopid, order_id and lines');
        }
        $location = $this->defaultLocation->for($shop);
        foreach ($data['lines'] as $line) {
            if (!is_array($line) || !is_string($line['variant_id'] ?? null) || !is_int($line['quantity'] ?? null) || $line['quantity'] < 1) {
                throw new InvalidValue('a line needs a variant_id and a positive quantity');
            }
            $label = $this->variants->find($shop, $line['variant_id'])['label'] ?? (is_string($line['sku'] ?? null) ? $line['sku'] : $line['variant_id']);
            $item = $this->stock->item($shop, $line['variant_id'], $location->id, lock: true) ?? StockItem::open($shop, $line['variant_id'], $location->id, $label);
            $movement = $item->apply(-$line['quantity'], MovementReason::SALE, $this->clock->now(), reference: $data['order_id'], allowNegative: true);
            $this->stock->save($item);
            $this->stock->addMovement($movement);
            $this->events->publish($item->pullEvents());
        }
    }
}
