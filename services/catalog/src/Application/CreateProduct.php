<?php

declare(strict_types=1);

namespace Gnango\Catalog\Application;

use Gnango\Catalog\Domain\Product;
use Gnango\Catalog\Domain\Variant;
use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\AlreadyExists;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Money\Money;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;

final readonly class CreateProduct
{
    public function __construct(
        private ProductRepository $products,
        private EventBus $events,
        private Clock $clock,
        private UnitOfWork $unitOfWork,
    ) {
    }

    /** @param list<array{sku: string, name: ?string, amount: int, currency: string}> $variants */
    public function __invoke(Actor $actor, string $name, array $variants): Product
    {
        $actor->require(Permission::CATALOG_WRITE);
        $shop = $actor->shop();
        $built = array_map(
            static fn (array $v): Variant => Variant::create($v['sku'], $v['name'], Money::of($v['amount'], $v['currency'])),
            $variants,
        );
        $product = Product::create($shop, $name, $built, $this->clock->now());

        // the product and its event are saved in one transaction, scoped to the shop
        return $this->unitOfWork->transactional($shop, function () use ($product, $shop): Product {
            foreach ($product->skus() as $sku) {
                if ($this->products->skuTaken($shop, $sku)) {
                    throw new AlreadyExists("reference {$sku} is already used in this shop");
                }
            }
            $this->products->add($product);
            $this->events->publish($product->pullEvents());

            return $product;
        });
    }
}
