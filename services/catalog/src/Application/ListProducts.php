<?php

declare(strict_types=1);

namespace Gnango\Catalog\Application;

use Gnango\Catalog\Domain\Product;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;

final readonly class ListProducts
{
    public function __construct(private ProductRepository $products, private UnitOfWork $unitOfWork)
    {
    }

    /** @return list<Product> */
    public function __invoke(Actor $actor, int $limit = 50): array
    {
        $actor->require(Permission::CATALOG_READ);
        $shop = $actor->shop();
        $limit = max(1, min($limit, 200));

        return $this->unitOfWork->transactional($shop, fn (): array => $this->products->list($shop, $limit));
    }
}
