<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;

/** Announces every stock line of the shop again (`inventory.stock.changed.v1`), for a consumer that must rebuild its view. */
final readonly class RepublishStock
{
    public function __construct(private StockRepository $stock, private EventBus $events, private UnitOfWork $unitOfWork)
    {
    }

    public function __invoke(Actor $actor): int
    {
        $actor->require(Permission::STOCK_ADJUST);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($shop): int {
            $count = 0;
            $after = null;
            do {
                $items = $this->stock->search($shop, null, false, null, $after, Warehouse::MAX_PAGE);
                foreach ($items as $item) {
                    $item->republish();
                    $this->stock->save($item);
                    $this->events->publish($item->pullEvents());
                    ++$count;
                }
                $after = $items === [] ? null : $items[array_key_last($items)]->id;
            } while (count($items) === Warehouse::MAX_PAGE);

            return $count;
        });
    }
}
