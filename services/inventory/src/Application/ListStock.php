<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Inventory\Domain\StockItem;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;

final readonly class ListStock
{
    public function __construct(private StockRepository $stock, private UnitOfWork $unitOfWork)
    {
    }

    /** @return list<StockItem> */
    public function __invoke(Actor $actor, int $limit = 50): array
    {
        $actor->require(Permission::STOCK_READ);
        $shop = $actor->shop();
        $limit = max(1, min($limit, 200));

        return $this->unitOfWork->transactional($shop, fn (): array => $this->stock->items($shop, $limit));
    }
}
