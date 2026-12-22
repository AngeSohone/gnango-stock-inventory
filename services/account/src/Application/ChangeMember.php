<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

use Gnango\Account\Domain\Shop;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;
use Gnango\Kernel\Security\Role;

final readonly class ChangeMember
{
    public function __construct(private ShopRepository $shops, private EventBus $events, private UnitOfWork $unitOfWork)
    {
    }

    public function __invoke(Actor $actor, string $userId, ?Role $role, ?bool $active): Shop
    {
        $actor->require(Permission::MEMBERS_MANAGE);

        return $this->unitOfWork->transactional($actor->shop(), function () use ($actor, $userId, $role, $active): Shop {
            $shop = $this->shops->get($actor->shop(), lock: true) ?? throw new NotFound('shop not found');
            $shop->changeMember($userId, $role, $active);
            $this->shops->update($shop);
            $this->events->publish($shop->pullEvents());

            return $shop;
        });
    }
}
