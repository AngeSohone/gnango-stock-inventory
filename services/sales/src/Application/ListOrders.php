<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;
use Gnango\Sales\Domain\Order;

final readonly class ListOrders
{
    public function __construct(private OrderRepository $orders, private UnitOfWork $unitOfWork)
    {
    }

    /** @return list<Order> */
    public function __invoke(Actor $actor, int $limit = 50): array
    {
        $actor->require(Permission::SALES_READ);
        $shop = $actor->shop();
        $limit = max(1, min($limit, 200));

        return $this->unitOfWork->transactional($shop, fn (): array => $this->orders->list($shop, $limit));
    }

    public function one(Actor $actor, string $id): Order
    {
        $actor->require(Permission::SALES_READ);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, fn (): Order => $this->orders->get($shop, $id) ?? throw new NotFound('order not found'));
    }
}
