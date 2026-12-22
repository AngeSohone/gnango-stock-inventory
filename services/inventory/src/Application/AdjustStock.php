<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Inventory\Domain\MovementReason;
use Gnango\Inventory\Domain\StockItem;
use Gnango\Inventory\Domain\StockMovement;
use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;

/** Receive goods, correct a count, record a loss: the level, the journal line and the event commit together. */
final readonly class AdjustStock
{
    public function __construct(
        private StockRepository $stock,
        private DefaultLocation $defaultLocation,
        private VariantRefRepository $variants,
        private EventBus $events,
        private Clock $clock,
        private UnitOfWork $unitOfWork,
    ) {
    }

    /** @return array{item: StockItem, movement: StockMovement} */
    public function __invoke(Actor $actor, string $variantId, int $quantity, MovementReason $reason, ?string $locationId = null, ?string $note = null): array
    {
        $actor->require(Permission::STOCK_WRITE);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($actor, $shop, $variantId, $quantity, $reason, $locationId, $note): array {
            $ref = $this->variants->find($shop, $variantId) ?? throw new NotFound('variant not found');
            $location = $locationId === null ? $this->defaultLocation->for($shop) : ($this->stock->location($shop, $locationId) ?? throw new NotFound('location not found'));
            $item = $this->stock->item($shop, $variantId, $location->id, lock: true) ?? StockItem::open($shop, $variantId, $location->id, $ref['label']);
            $movement = $item->apply($quantity, $reason, $this->clock->now(), null, $note, $actor->userId);
            $this->stock->save($item);
            $this->stock->addMovement($movement);
            $this->events->publish($item->pullEvents());

            return ['item' => $item, 'movement' => $movement];
        });
    }
}
