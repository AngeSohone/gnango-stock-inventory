<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

use Gnango\Account\Domain\Shop;
use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;

/** A platform administrator opens a shop. */
final readonly class CreateShop
{
    public function __construct(
        private ShopRepository $shops,
        private EventBus $events,
        private Clock $clock,
        private UnitOfWork $unitOfWork,
    ) {
    }

    public function __invoke(Actor $actor, string $name, string $currency): Shop
    {
        $actor->require(Permission::SHOPS_MANAGE);
        $shop = Shop::create($name, $currency, $this->clock->now());

        // the shop does not exist yet, so no shop scope: a platform-level transaction; the shop and its event commit together
        return $this->unitOfWork->system(function () use ($shop): Shop {
            $this->shops->add($shop);
            $this->events->publish($shop->pullEvents());

            return $shop;
        });
    }
}
