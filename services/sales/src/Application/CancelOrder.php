<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;
use Gnango\Sales\Domain\Order;

final readonly class CancelOrder
{
    public function __construct(private OrderRepository $orders, private EventBus $events, private UnitOfWork $unitOfWork)
    {
    }

    public function __invoke(Actor $actor, string $orderId): Order
    {
        $actor->require(Permission::SALES_WRITE);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($shop, $orderId): Order {
            $order = $this->orders->get($shop, $orderId, lock: true) ?? throw new NotFound('order not found');
            $order->cancel();
            $this->orders->update($order);
            $this->events->publish($order->pullEvents());

            return $order;
        });
    }
}
