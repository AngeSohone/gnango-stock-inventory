<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

use Gnango\Account\Domain\Shop;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;

final readonly class GetShop
{
    public function __construct(private ShopRepository $shops, private UnitOfWork $unitOfWork)
    {
    }

    public function __invoke(Actor $actor, string $id): Shop
    {
        $find = fn (): Shop => $this->shops->get($id) ?? throw new NotFound('shop not found');
        if ($actor->can(Permission::SHOPS_MANAGE)) {
            return $this->unitOfWork->system($find);
        }
        // an owner or vendor only ever sees their own shop: another shop's id looks like a missing one
        if ($actor->shopId !== $id) {
            throw new NotFound('shop not found');
        }

        return $this->unitOfWork->transactional($id, $find);
    }
}
