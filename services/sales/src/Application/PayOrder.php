<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\PaymentMethod;

/** The sale is confirmed: the order and its `sales.order.paid.v1` event commit together, and once only. */
final readonly class PayOrder
{
    public function __construct(private OrderRepository $orders, private EventBus $events, private Clock $clock, private UnitOfWork $unitOfWork)
    {
    }

    public function __invoke(Actor $actor, string $orderId, PaymentMethod $method): Order
    {
        $actor->require(Permission::SALES_WRITE);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($shop, $orderId, $method): Order {
            $order = $this->orders->get($shop, $orderId, lock: true) ?? throw new NotFound('order not found');
            $order->pay($method, $this->clock->now());
            $this->orders->update($order);
            $this->events->publish($order->pullEvents());

            return $order;
        });
    }
}
