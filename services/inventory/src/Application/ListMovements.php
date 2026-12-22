<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Inventory\Domain\StockMovement;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;

final readonly class ListMovements
{
    public function __construct(private StockRepository $stock, private VariantRefRepository $variants, private UnitOfWork $unitOfWork)
    {
    }

    /** @return list<StockMovement> */
    public function __invoke(Actor $actor, string $variantId, int $limit = 50): array
    {
        $actor->require(Permission::STOCK_READ);
        $shop = $actor->shop();
        $limit = max(1, min($limit, 200));

        return $this->unitOfWork->transactional($shop, function () use ($shop, $variantId, $limit): array {
            $this->variants->find($shop, $variantId) ?? throw new NotFound('variant not found');

            return $this->stock->movements($shop, $variantId, $limit);
        });
    }
}
