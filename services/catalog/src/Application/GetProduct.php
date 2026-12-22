<?php

declare(strict_types=1);

namespace Gnango\Catalog\Application;

use Gnango\Catalog\Domain\Product;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;

final readonly class GetProduct
{
    public function __construct(private ProductRepository $products, private UnitOfWork $unitOfWork)
    {
    }

    public function __invoke(Actor $actor, string $id): Product
    {
        $actor->require(Permission::CATALOG_READ);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional(
            $shop,
            fn (): Product => $this->products->get($shop, $id) ?? throw new NotFound('product not found'),
        );
    }
}
