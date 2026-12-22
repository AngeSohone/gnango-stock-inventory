<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;
use Gnango\Sales\Domain\Channel;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\OrderStatus;

/** Reading, shipping and refunding the shop's orders. */
final readonly class ManageOrders
{
    public function __construct(private OrderRepository $orders, private ProfileRepository $profiles, private EventBus $events, private Clock $clock, private UnitOfWork $unitOfWork)
    {
    }

    /** @return list<Order> */
    public function list(Actor $actor, ?OrderStatus $status = null, ?Channel $channel = null, ?string $customerId = null, int $limit = 50): array
    {
        $actor->require(Permission::SALES_READ);
        $shop = $actor->shop();
        $limit = max(1, min($limit, 200));

        return $this->unitOfWork->transactional($shop, fn (): array => $this->orders->list($shop, $status, $channel, $customerId, $limit));
    }

    public function get(Actor $actor, string $id): Order
    {
        $actor->require(Permission::SALES_READ);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, fn (): Order => $this->orders->get($shop, $id) ?? throw new NotFound('order not found'));
    }

    public function ship(Actor $actor, string $id, string $carrier, string $trackingCode, ?string $trackingUrl): Order
    {
        $actor->require(Permission::SALES_WRITE);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($shop, $id, $carrier, $trackingCode, $trackingUrl): Order {
            $order = $this->orders->get($shop, $id, lock: true) ?? throw new NotFound('order not found');
            if ($order->ship($carrier, $trackingCode, $trackingUrl, $this->clock->now())) {
                $this->orders->update($order);
                $this->events->publish($order->pullEvents());
            }

            return $order;
        });
    }

    public function refund(Actor $actor, string $id, string $reason): Order
    {
        $actor->require(Permission::SALES_MANAGE);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($shop, $id, $reason): Order {
            $order = $this->orders->get($shop, $id, lock: true) ?? throw new NotFound('order not found');
            $order->refund($reason, $this->clock->now());
            $this->orders->update($order);
            $this->events->publish($order->pullEvents());

            return $order;
        });
    }

    /** @return array<string, mixed> the receipt of a paid order (shop name, lines, VAT, totals) */
    public function receipt(Actor $actor, string $id): array
    {
        $actor->require(Permission::SALES_READ);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, function () use ($shop, $id): array {
            $order = $this->orders->get($shop, $id) ?? throw new NotFound('order not found');

            return $this->receiptOf($order, $this->profiles->get($shop)?->name);
        });
    }

    /** @return array<string, mixed> the receipt behind the customer's link */
    public function publicReceipt(string $token): array
    {
        return $this->unitOfWork->system(function () use ($token): array {
            $order = $this->orders->byToken($token) ?? throw new NotFound('order not found');

            return $this->receiptOf($order, $this->profiles->get($order->shopId)?->name);
        });
    }

    /** The order a customer sees from their link: its status and tracking. */
    public function viewPublic(string $token): Order
    {
        return $this->unitOfWork->system(fn (): Order => $this->orders->byToken($token) ?? throw new NotFound('order not found'));
    }

    /** @return array<string, mixed> */
    private function receiptOf(Order $order, ?string $shopName): array
    {
        if ($order->receiptNumber() === null) {
            throw new NotFound('this order has no receipt yet: it is not paid');
        }

        return ['receipt_number' => $order->receiptNumber(), 'shop' => $shopName, 'order' => $order->toArray()];
    }
}
